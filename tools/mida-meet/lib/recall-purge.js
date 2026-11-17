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
} = {}) {
    const file = path.join(dir, PURGE_FILE);
    const load = () => {
        try {
            const v = JSON.parse(fs.readFileSync(file, 'utf8'));
            return v && typeof v === 'object' && !Array.isArray(v) ? v : {};
        } catch { return {}; }
    };
    const save = (q) => { fs.mkdirSync(dir, { recursive: true }); writeFileAtomic(file, JSON.stringify(q)); };
    let running = null;

    function enqueue(botId, sid = null) {
        if (typeof botId !== 'string' || botId === '') return false;
        const q = load();
        if (q[botId]) return false;
        q[botId] = { sid, attempts: 0, nextAt: now(), queuedAt: new Date(now()).toISOString() };
        save(q);
        return true;
    }

    async function process() {
        const q = load();
        for (const [botId, entry] of Object.entries(q)) {
            if (entry.nextAt > now()) continue;
            try {
                await deleteMedia(botId);
                delete q[botId];
                console.log(`[${entry.sid || '-'}] Recall media deleted for bot ${botId}`);
            } catch (e) {
                const status = Number(e?.status) || null;
                // 404: the bot (and its media) is already gone at Recall; nothing left to delete.
                if (status === 404) { delete q[botId]; console.log(`[${entry.sid || '-'}] Recall bot ${botId} already gone`); continue; }
                entry.attempts += 1;
                if (entry.attempts >= maxAttempts) {
                    delete q[botId];
                    console.error(`[${entry.sid || '-'}] Recall media deletion GAVE UP for bot ${botId} after ${entry.attempts} attempts (last status ${status ?? 'network'}); delete it by hand`);
                    continue;
                }
                entry.nextAt = now() + Math.min(maxMs, baseMs * 2 ** (entry.attempts - 1));
                // Status only: provider bodies may reflect meeting content.
                console.warn(`[${entry.sid || '-'}] Recall media deletion failed for bot ${botId} (status ${status ?? 'network'}), attempt ${entry.attempts}; retrying later`);
            }
        }
        save(q);
    }

    /** One pass over the due entries; concurrent calls share the pass in flight. Never rejects. */
    function runOnce() {
        if (!running) running = process().catch((e) => console.error(`Recall purge pass failed: ${e?.message || e}`)).finally(() => { running = null; });
        return running;
    }

    return { enqueue, runOnce, pending: () => load() };
}
