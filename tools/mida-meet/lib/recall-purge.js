// LF-1845 (RGPD): once the platform holds its own verified copy of a meeting (artifact ACK), the copy
// Recall keeps for us (retention 720 h, see recall.js) has no purpose left. This queue asks Recall to
// delete that bot's media, retries with backoff, survives restarts (DATA_DIR/recall-purge.json) and
// never blocks anything: a failure is logged and tried again later, and the minutes are already stored.
// Off unless MIDA_MEET_RECALL_DELETE_MEDIA=1.
import fs from 'node:fs';
import path from 'node:path';
import { writeFileAtomic } from './store.js';

export const PURGE_FILE = 'recall-purge.json';

export function createRecallPurge({
    dir,
    deleteMedia,
    now = () => Date.now(),
    maxAttempts = 20,
    // 400/401/403 will not fix themselves by waiting (bad id, bad key): give up sooner.
    permanentAttempts = 3,
    baseMs = 60 * 1000,
    maxMs = 6 * 60 * 60 * 1000,
    doneDays = 60,
} = {}) {
    const file = path.join(dir, PURGE_FILE);
    // File shape: { queue: { botId: entry }, done: { botId: {sid, at} }, failed: { botId: {sid, status,
    // attempts, firstAt, lastAt} } }. `done` remembers bots whose media is already deleted so a later
    // catch-up (worker DELETE / sweep) never asks Recall twice. `failed` is the durable trace of a
    // give-up: kept until a later success or until someone removes the entry by hand.
    const obj = (v) => (v && typeof v === 'object' && !Array.isArray(v) ? v : {});
    const load = () => {
        let raw;
        try { raw = fs.readFileSync(file, 'utf8'); } catch { return { queue: {}, done: {}, failed: {} }; }
        let v;
        try { v = JSON.parse(raw); } catch { v = null; }
        if (!v || typeof v !== 'object' || Array.isArray(v)) {
            // Keep the unreadable file for a human instead of letting the next save wipe it. Renamed,
            // so this logs once.
            const keep = `${file}.corrupt-${new Date(now()).toISOString().replace(/[:.]/g, '-')}`;
            try { fs.renameSync(file, keep); } catch { /* next load retries */ }
            console.error(`Recall purge store unreadable; kept as ${path.basename(keep)}, starting empty`);
            return { queue: {}, done: {}, failed: {} };
        }
        return { queue: obj(v.queue), done: obj(v.done), failed: obj(v.failed) };
    };
    const save = (state) => { fs.mkdirSync(dir, { recursive: true }); writeFileAtomic(file, JSON.stringify(state)); };
    /** Read, change and write in one synchronous step: nothing else can interleave (single thread). */
    const update = (fn) => { const state = load(); fn(state); save(state); };
    let running = null;

    function enqueue(botId, sid = null) {
        if (typeof botId !== 'string' || botId === '') return false;
        let added = false;
        update((state) => {
            if (state.queue[botId] || state.done[botId]) return;
            state.queue[botId] = { sid, attempts: 0, nextAt: now(), queuedAt: new Date(now()).toISOString() };
            added = true;
        });
        return added;
    }

    const finished = (botId, sid) => update((state) => {
        delete state.queue[botId];
        delete state.failed[botId];
        state.done[botId] = { sid, at: new Date(now()).toISOString() };
        // Keep the memory bounded: a bot older than doneDays cannot come back from a catch-up anyway.
        const cutoff = now() - doneDays * 86400000;
        for (const [id, d] of Object.entries(state.done)) if (Date.parse(d?.at) < cutoff) delete state.done[id];
    });

    async function process() {
        const due = Object.entries(load().queue).filter(([, e]) => e.nextAt <= now()).map(([id]) => id);
        for (const botId of due) {
            // Each entry is re-read after the await and changed by key, so an enqueue made while this
            // pass was waiting on Recall is never overwritten (#1466 review, lost update).
            const entry = load().queue[botId];
            if (!entry) continue;
            try {
                await deleteMedia(botId);
                finished(botId, entry.sid);
                console.log(`[${entry.sid || '-'}] Recall media deleted for bot ${botId}`);
            } catch (e) {
                const status = Number(e?.status) || null;
                // 404: the bot is gone at Recall. Only 2xx/404 count as done. 409 may mean a deletion is
                // already in progress, but also that the bot is still in a call: we cannot tell which, so
                // it is retried like any transient error (#1466 review).
                if (status === 404) { finished(botId, entry.sid); console.log(`[${entry.sid || '-'}] Recall media for bot ${botId} already gone (404)`); continue; }
                const limit = [400, 401, 403].includes(status) ? permanentAttempts : maxAttempts;
                let gaveUp = false;
                update((state) => {
                    const cur = state.queue[botId];
                    if (!cur) return;
                    const at = new Date(now()).toISOString();
                    cur.attempts += 1;
                    cur.firstAt ??= at;
                    if (cur.attempts >= limit) {
                        delete state.queue[botId];
                        state.failed[botId] = { sid: cur.sid, status, attempts: cur.attempts, firstAt: state.failed[botId]?.firstAt ?? cur.firstAt, lastAt: at };
                        gaveUp = cur.attempts;
                        return;
                    }
                    cur.nextAt = now() + Math.min(maxMs, baseMs * 2 ** (cur.attempts - 1));
                });
                if (gaveUp) {
                    console.error(`[${entry.sid || '-'}] Recall media deletion GAVE UP for bot ${botId} after ${gaveUp} attempts (last status ${status ?? 'network'}); kept in ${PURGE_FILE} "failed"; delete it by hand`);
                } else {
                    // Status only: provider bodies may reflect meeting content.
                    console.warn(`[${entry.sid || '-'}] Recall media deletion failed for bot ${botId} (status ${status ?? 'network'}); retrying later`);
                }
            }
        }
    }

    /** One pass over the due entries; concurrent calls share the pass in flight. Never rejects. */
    function runOnce() {
        if (!running) running = process().catch((e) => console.error(`Recall purge pass failed: ${e?.message || e}`)).finally(() => { running = null; });
        return running;
    }

    return { enqueue, runOnce, pending: () => load().queue, done: () => load().done, failed: () => load().failed };
}
