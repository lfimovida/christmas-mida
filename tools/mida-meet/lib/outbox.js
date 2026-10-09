// Per-meeting callback outbox: worker → platform (callback_url + bearer callback_token).
// Every event / state / minutes payload is written to DATA_DIR/meetings/<sid>/outbox.json BEFORE any
// delivery attempt, delivered strictly in order (one request in flight per meeting), and removed only
// after a 2xx. Failures retry with exponential backoff, forever: nothing is dropped except on 410 Gone
// (the platform says the meeting no longer exists). A restart resumes from the file.
//   POST <callback_url>/events   {uuid, events: [{seq, at, kind, text, speaker?, confidence?, ...}]}
//   POST <callback_url>/state    {uuid, status, recall_status, bot_id, started_at, ended_at, muted, suggestions, usage}
//   POST <callback_url>/minutes  {uuid, transcript_ready, minutes_text, decisions, tasks, ...}
// Each request carries X-Mida-Meet-Delivery: <uuid>:<item id> so the platform can ignore a repeat
// (a 2xx that got lost on the way back is delivered again); events also carry a per-meeting `seq`.
import fs from 'node:fs';
import * as store from './store.js';

const log = (sid, msg) => console.log(`[${new Date().toISOString()}] [${sid}] outbox: ${msg}`);

export class Outbox {
    /**
     * @param {{ sid: string, uuid: string, url: string|null, token: string|null,
     *           cfg: { batchMs: number, maxBatch: number, retryBaseMs: number, retryMaxMs: number, timeoutMs: number },
     *           fetchImpl?: typeof fetch }} o
     */
    constructor({ sid, uuid, url, token, cfg, fetchImpl = fetch }) {
        this.sid = sid;
        this.uuid = uuid;
        this.url = url ? url.replace(/\/$/, '') : null;
        this.token = token;
        this.cfg = cfg;
        this.fetch = fetchImpl;
        this.path = store.file(sid, 'outbox.json');
        this.state = this.load();
        this.timer = null;
        this.sending = false;
        this.stopped = false;
        this.waiters = [];
        this.delivered = 0;
        if (this.state.items.length) this.kick(0);
    }

    enabled() {
        return !!this.url;
    }

    load() {
        try {
            const s = JSON.parse(fs.readFileSync(this.path, 'utf8'));
            return { seq: s.seq || 0, nextId: s.nextId || 1, items: Array.isArray(s.items) ? s.items : [] };
        } catch {
            return { seq: 0, nextId: 1, items: [] };
        }
    }

    persist() {
        fs.writeFileSync(this.path + '.tmp', JSON.stringify(this.state));
        fs.renameSync(this.path + '.tmp', this.path);
    }

    /** Queue one event; consecutive events share a batch (up to maxBatch, flushed after batchMs). */
    event(ev) {
        if (!this.enabled()) return null;
        const e = { seq: ++this.state.seq, at: new Date().toISOString(), ...ev };
        const last = this.state.items.at(-1);
        if (last && last.type === 'events' && !last.sealed && last.body.events.length < this.cfg.maxBatch) {
            last.body.events.push(e);
        } else {
            this.state.items.push({ id: this.state.nextId++, type: 'events', body: { uuid: this.uuid, events: [e] }, createdAt: Date.now(), attempts: 0, nextAt: 0 });
        }
        this.persist();
        this.kick(this.cfg.batchMs);
        return e;
    }

    /** Queue a state / minutes callback (each one its own request, in order after earlier events). */
    send(type, body) {
        if (!this.enabled()) return;
        this.state.items.push({ id: this.state.nextId++, type, body: { uuid: this.uuid, ...body }, createdAt: Date.now(), attempts: 0, nextAt: 0 });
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

    async pump() {
        if (this.sending || this.stopped) return;
        this.sending = true;
        try {
            while (!this.stopped && this.state.items.length) {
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
                const outcome = await this.post(head);
                if (outcome === 'delivered' || outcome === 'gone') {
                    this.state.items.shift();
                    this.delivered++;
                    if (outcome === 'gone') log(this.sid, `${head.type} #${head.id} dropped: platform answered 410 Gone`);
                } else {
                    head.attempts++;
                    const wait = Math.min(this.cfg.retryMaxMs, this.cfg.retryBaseMs * 2 ** (head.attempts - 1));
                    head.nextAt = Date.now() + wait;
                    head.lastError = outcome;
                    log(this.sid, `${head.type} #${head.id} attempt ${head.attempts} failed (${outcome}); retry in ${wait} ms`);
                }
                this.persist();
            }
        } finally {
            this.sending = false;
        }
        if (!this.state.items.length) this.waiters.splice(0).forEach((r) => r());
        else if (!this.stopped && !this.timer) this.kick(Math.max(0, this.state.items[0].nextAt - Date.now()));
    }

    async post(item) {
        const ctrl = new AbortController();
        const t = setTimeout(() => ctrl.abort(), this.cfg.timeoutMs);
        try {
            const res = await this.fetch(`${this.url}/${item.type}`, {
                method: 'POST',
                headers: {
                    authorization: `Bearer ${this.token}`,
                    'content-type': 'application/json',
                    accept: 'application/json',
                    'x-mida-meet-delivery': `${this.uuid}:${item.id}`,
                },
                body: JSON.stringify(item.body),
                signal: ctrl.signal,
            });
            await res.arrayBuffer().catch(() => null);
            if (res.ok || res.status === 409) return 'delivered';
            if (res.status === 410) return 'gone';
            return `HTTP ${res.status}`;
        } catch (e) {
            return e.name === 'AbortError' ? 'timeout' : (e.cause?.code || e.message || 'network error');
        } finally {
            clearTimeout(t);
        }
    }

    /** Resolves when everything queued so far has been delivered (tests, graceful shutdown). */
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
}
