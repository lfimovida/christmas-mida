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
    baseMs = 60 * 1000,
    maxMs = 6 * 60 * 60 * 1000,
    doneDays = 60,
} = {}) {
    const file = path.join(dir, PURGE_FILE);
    // File shape: { queue: { botId: entry }, done: { botId: isoTime } }. `done` remembers bots whose
    // media is already deleted so a later catch-up (worker DELETE / sweep) never asks Recall twice.
    const load = () => {
        try {
            const v = JSON.parse(fs.readFileSync(file, 'utf8'));
            if (!v || typeof v !== 'object' || Array.isArray(v)) return { queue: {}, done: {} };
            return { queue: v.queue && typeof v.queue === 'object' ? v.queue : {}, done: v.done && typeof v.done === 'object' ? v.done : {} };
        } catch { return { queue: {}, done: {} }; }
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

    const finished = (botId) => update((state) => {
        delete state.queue[botId];
        state.done[botId] = new Date(now()).toISOString();
        // Keep the memory bounded: a bot older than doneDays cannot come back from a catch-up anyway.
        const cutoff = now() - doneDays * 86400000;
        for (const [id, at] of Object.entries(state.done)) if (Date.parse(at) < cutoff) delete state.done[id];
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
                finished(botId);
                console.log(`[${entry.sid || '-'}] Recall media deleted for bot ${botId}`);
            } catch (e) {
                const status = Number(e?.status) || null;
                // 404: the bot is gone at Recall. 409: a media deletion for it is already in progress.
                if (status === 404 || status === 409) { finished(botId); console.log(`[${entry.sid || '-'}] Recall media for bot ${botId} already gone or being deleted (${status})`); continue; }
                let gaveUp = false;
                update((state) => {
                    const cur = state.queue[botId];
                    if (!cur) return;
                    cur.attempts += 1;
                    if (cur.attempts >= maxAttempts) { delete state.queue[botId]; gaveUp = cur.attempts; return; }
                    cur.nextAt = now() + Math.min(maxMs, baseMs * 2 ** (cur.attempts - 1));
                });
                if (gaveUp) {
                    console.error(`[${entry.sid || '-'}] Recall media deletion GAVE UP for bot ${botId} after ${gaveUp} attempts (last status ${status ?? 'network'}); delete it by hand`);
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

    return { enqueue, runOnce, pending: () => load().queue, done: () => load().done };
}
