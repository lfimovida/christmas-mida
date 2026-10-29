// Per-meeting callback outbox: worker → platform (callback_url + bearer callback_token).
// Every event / state / minutes payload is written to DATA_DIR/meetings/<sid>/outbox.json BEFORE any
// delivery attempt, delivered strictly in order (one request in flight per meeting), and removed after
// a 2xx. A restart resumes from the file. What the platform answers decides the rest:
//   2xx, 409 (duplicate)         delivered
//   410 Gone                     dropped (the platform no longer knows the meeting)
//   other 4xx (400, 422, ...)    the platform rejects this payload: retried, dropped after
//                                `clientErrorAttempts` attempts so one poison item never blocks the queue
//   5xx, 401, 403, 404, 408,     exponential backoff (capped), dropped after `giveUpMs` (default 6 h):
//   429, timeout, network        a redeploy or a token rotation must not lose callbacks
// `minutes` and the final `state` (ended/failed) are never dropped before `giveUpMs`, whatever the answer.
// Every drop is logged and reported to the meeting (onDrop → an `error` event, itself queued).
//   POST <callback_url>/events   {uuid, events: [{seq, at, kind, text, speaker?, confidence?, ...}]}
//   POST <callback_url>/state    {uuid, status, recall_status, bot_id, started_at, ended_at, muted, suggestions, usage}
//   POST <callback_url>/minutes  {uuid, transcript_ready, minutes_text, decisions, tasks, ...}
// Each request carries X-Mida-Meet-Delivery: <uuid>:<item id> so the platform can ignore a repeat
// (a 2xx that got lost on the way back is delivered again); events also carry a per-meeting `seq`.
import fs from 'node:fs';
import * as store from './store.js';
import { request } from './http.js';
import { config } from './config.js';

export const MAX_EVENT_TEXT = 2000;
const log = (sid, msg) => console.log(`[${new Date().toISOString()}] [${sid}] outbox: ${msg}`);

export class Outbox {
    /**
     * @param {{ sid: string, uuid: string, url: string|null, token: string|null,
     *           cfg: { batchMs: number, maxBatch: number, retryBaseMs: number, retryMaxMs: number, timeoutMs: number,
     *                  giveUpMs: number, clientErrorAttempts: number },
     *           fetchImpl?: typeof fetch, onDrop?: (item: object, reason: string) => void }} o
     */
    constructor({ sid, uuid, generation = null, url, token, cfg, fetchImpl = fetch, onDrop = null, mayDeliver = () => true }) {
        this.sid = sid;
        this.uuid = uuid;
        this.generation = generation;
        this.cfg = cfg;
        this.fetch = fetchImpl;
        this.onDrop = onDrop;
        this.mayDeliver = mayDeliver;
        this.setTarget(url, token);
        this.path = store.file(sid, 'outbox.json');
        this.state = this.load();
        this.timer = null;
        this.sending = false;
        this.stopped = false;
        this.disposed = false;
        this.waiters = [];
        this.delivered = 0;
        this.dropped = 0;
        if (this.state.items.length) this.kick(0);
    }

    /** The platform may rotate the callback token (or URL): pending items go to the new target. */
    setTarget(url, token) {
        this.url = url ? url.replace(/\/$/, '') : null;
        this.token = token;
    }

    enabled() {
        return !!this.url && !this.disposed;
    }

    load() {
        if (!fs.existsSync(this.path)) return { seq: 0, nextId: 1, items: [] };
        try {
            const s = JSON.parse(fs.readFileSync(this.path, 'utf8'));
            if (!Number.isSafeInteger(s.seq) || !Number.isSafeInteger(s.nextId) || !Array.isArray(s.items)) throw new Error('invalid outbox shape');
            return { seq: s.seq, nextId: s.nextId, items: s.items };
        } catch (e) {
            console.error(`[${this.sid}] outbox is corrupt and was not reset`);
            return { seq: 0, nextId: 1, items: [], corrupt: true };
        }
    }

    persist() {
        if (this.disposed) return;
        store.writeFileAtomic(this.path, JSON.stringify(this.state));
    }

    /** Queue one event; consecutive events share a batch (up to maxBatch, flushed after batchMs). */
    event(ev) {
        if (!this.enabled() || this.state.corrupt) return null;
        const e = { seq: ++this.state.seq, at: new Date().toISOString(), ...ev };
        if (typeof e.text === 'string' && e.text.length > MAX_EVENT_TEXT) e.text = e.text.slice(0, MAX_EVENT_TEXT - 1) + '…';
        if (typeof e.speaker === 'string') e.speaker = e.speaker.slice(0, 200);
        const last = this.state.items.at(-1);
        if (last && last.type === 'events' && !last.sealed && last.body.events.length < this.cfg.maxBatch) {
            last.body.events.push(e);
        } else {
            this.state.items.push({ id: this.state.nextId++, type: 'events', body: { uuid: this.uuid, generation: this.generation, events: [e] }, createdAt: Date.now(), attempts: 0, nextAt: 0 });
        }
        this.persist();
        this.kick(this.cfg.batchMs);
        return e;
    }

    /** Queue a state / minutes callback (each one its own request, in order after earlier events). */
    send(type, body) {
        if (!this.enabled() || this.state.corrupt) return;
        this.state.items.push({ id: this.state.nextId++, type, body: { uuid: this.uuid, generation: this.generation, ...body }, createdAt: Date.now(), attempts: 0, nextAt: 0 });
        this.persist();
        this.kick(0);
    }

    pending() {
        return this.state.items.length;
    }

    kick(delay) {
        if (this.stopped || this.sending) return;
        if (this.timer) clearTimeout(this.timer);
        this.timer = setTimeout(() => { this.timer = null; this.pump(); }, Math.max(0, delay));
        this.timer.unref?.();
    }

    drop(head, reason) {
        this.state.items.shift();
        this.dropped++;
        log(this.sid, `${head.type} #${head.id} dropped: ${reason}`);
        // A notice about a dropped notice would loop: those are only logged.
        const onlyNotices = head.type === 'events' && head.body.events.every((e) => e.outbox_drop);
        if (!onlyNotices) this.onDrop?.(head, reason);
    }

    async pump() {
        if (this.sending || this.stopped) return;
        this.sending = true;
        try {
            while (!this.stopped && this.state.items.length) {
                // A held content item must not prevent a safe control-state update.
                // Preserve original IDs/bodies for eventual authorized replay.
                const allowed = this.state.items.findIndex(item => this.mayDeliver(item));
                if (allowed < 0) break;
                if (allowed > 0) {
                    this.state.items.unshift(...this.state.items.splice(allowed, 1));
                    this.persist();
                }
                const head = this.state.items[0];
                const now = Date.now();
                // Let a lone open batch collect more events; anything queued behind it flushes it now.
                if (head.type === 'events' && !head.sealed && this.state.items.length === 1 && now - head.createdAt < this.cfg.batchMs) {
                    this.sending = false;
                    return this.kick(head.createdAt + this.cfg.batchMs - now);
                }
                if (head.nextAt > now) {
                    this.sending = false;
                    return this.kick(head.nextAt - now);
                }
                head.sealed = true;
                const r = await this.post(head);
                if (this.disposed) return;
                if (r.kind === 'delivered') {
                    this.state.items.shift();
                    this.delivered++;
                } else if (r.kind === 'gone') {
                    this.drop(head, 'platform answered 410 Gone');
                } else {
                    head.attempts++;
                    head.lastError = r.why;
                    const precious = head.type === 'minutes' || (head.type === 'state' && ['ended', 'failed'].includes(head.body.status));
                    if (r.kind === 'rejected' && !precious && head.attempts >= this.cfg.clientErrorAttempts) {
                        this.drop(head, `platform rejected it ${head.attempts} times (${r.why})`);
                    } else if (Date.now() - head.createdAt >= this.cfg.giveUpMs) {
                        this.drop(head, `undeliverable for ${Math.round((Date.now() - head.createdAt) / 60000)} min (${r.why})`);
                    } else {
                        const wait = Math.min(this.cfg.retryMaxMs, this.cfg.retryBaseMs * 2 ** (head.attempts - 1));
                        head.nextAt = Date.now() + wait;
                        log(this.sid, `${head.type} #${head.id} attempt ${head.attempts} failed (${r.why}); retry in ${wait} ms`);
                    }
                }
                this.persist();
            }
        } finally {
            this.sending = false;
        }
        if (!this.state.items.length) this.waiters.splice(0).forEach((res) => res());
        else if (!this.stopped && !this.timer) this.kick(Math.max(0, this.state.items[0].nextAt - Date.now()));
    }

    /** @returns {Promise<{kind: 'delivered'|'gone'|'rejected'|'retry', why?: string}>} */
    async post(item) {
        try {
            const target = new URL(this.url);
            const local = target.protocol === 'http:' && config.allowHttp && /^(localhost|127\.0\.0\.1)$/.test(target.hostname);
            if (this.fetch === globalThis.fetch && !local && (target.protocol !== 'https:' || !config.callbackOrigins.includes(target.origin))) throw new Error('callback origin not allowed');
            target.pathname = `${target.pathname.replace(/\/$/, '')}/${item.type}`;
            const res = await request(this.fetch, target.href, {
                method: 'POST',
                headers: {
                    authorization: `Bearer ${this.token}`,
                    'content-type': 'application/json',
                    accept: 'application/json',
                    'x-mida-meet-delivery': `${this.uuid}:${item.id}`,
                },
                body: JSON.stringify(item.body),
            }, { timeoutMs: this.cfg.timeoutMs, maxBytes: 1024 * 1024 });
            if (res.ok || res.status === 409) return { kind: 'delivered' };
            if (res.status === 410) return { kind: 'gone' };
            const why = `HTTP ${res.status}`;
            if (res.status >= 400 && res.status < 500 && ![401, 403, 404, 408, 429].includes(res.status)) return { kind: 'rejected', why };
            return { kind: 'retry', why };
        } catch {
            return { kind: 'retry', why: 'callback request failed' };
        }
    }

    /** Resolves when everything queued so far has been delivered or dropped (tests, graceful shutdown). */
    drained() {
        if (!this.state.items.length) return Promise.resolve();
        this.kick(0);
        return new Promise((r) => this.waiters.push(r));
    }

    stop() {
        this.stopped = true;
        if (this.timer) clearTimeout(this.timer);
        this.timer = null;
    }

    /** The meeting was deleted: forget everything, write nothing more. */
    dispose() {
        this.stop();
        this.disposed = true;
        this.waiters.splice(0).forEach((r) => r());
    }
}
