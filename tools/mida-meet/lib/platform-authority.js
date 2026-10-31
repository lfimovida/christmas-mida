// Production capture authority (André 29/10): the organiser's declaration at meeting creation on
// the platform (lf-seguros-web MeetingAuthority). The worker asks the platform, never itself:
//   POST <callback_url>/authority  {operation, uuid, generation, bot_id, phase, nonce}
//   Authorization: Bearer <meeting callback_token>
//   X-Mida-Meet-Signature: hex HMAC-SHA256(MIDA_MEET_WORKER_TOKEN, body)
// and accepts only a response signed over `<nonce>.<body>` with the same key. Fail closed: any
// error, timeout, unsigned or malformed answer is "unverified"; only a signed 423/410 is a denial
// (capture stops at once). Per-participant verification is out of scope (separate card).
import crypto from 'node:crypto';
import { config } from './config.js';
import { request } from './http.js';
import { askAssistant } from './platform-assistant.js';

export const SIGNATURE_HEADER = 'x-mida-meet-signature';
const LOCAL_HOST = /^(localhost|127\.0\.0\.1)$/;
const HOLD = 'provider_pre_capture_unverified';
export const signBody = (key, body) => crypto.createHmac('sha256', key).update(body).digest('hex');
const unverified = (why) => Object.assign(new Error(`platform authority unavailable: ${why}`), { status: 423, code: HOLD });
const denied = (reason) => Object.assign(new Error(`platform authority denied: ${reason}`), { status: 423, code: HOLD, denied: true, reason });
const safeEqual = (a, b) => typeof a === 'string' && typeof b === 'string' && a.length === b.length
    && crypto.timingSafeEqual(Buffer.from(a), Buffer.from(b));

/** Wraps deps with verifyCaptureAuthority + attachWorker (periodic awaiting/lease checks). */
export function platformAuthority(deps, { key = config.workerToken, fetchImpl = deps.fetchCallback || globalThis.fetch,
    timeoutMs = 10000, intervalMs = 30000 } = {}) {
    if (typeof key !== 'string' || key.length < 16) throw new Error('platform authority key unavailable');
    let worker = null;
    const metaFor = (uuid) => worker?.meetings.get(String(uuid).toLowerCase().replace(/-/g, ''))?.meta || null;

    async function verifyCaptureAuthority(ctx) {
        const meta = metaFor(ctx?.uuid);
        if (!meta || meta.uuid !== ctx.uuid || meta.generation !== ctx.generation) throw unverified('meeting unknown');
        if (typeof meta.callbackUrl !== 'string' || typeof meta.callbackToken !== 'string' || !meta.callbackToken) throw unverified('no callback');
        const target = new URL(meta.callbackUrl);
        const local = target.protocol === 'http:' && config.allowHttp && LOCAL_HOST.test(target.hostname);
        if (fetchImpl === globalThis.fetch && !local && (target.protocol !== 'https:' || !config.callbackOrigins.includes(target.origin))) throw unverified('callback origin not allowed');
        target.pathname = `${target.pathname.replace(/\/$/, '')}/authority`;
        const nonce = crypto.randomBytes(24).toString('base64url');
        const body = JSON.stringify({ operation: ctx.operation, uuid: ctx.uuid, generation: ctx.generation, bot_id: ctx.botId || null, phase: ctx.phase || 'live', nonce });
        let res, text;
        try {
            res = await request(fetchImpl, target.href, {
                method: 'POST',
                headers: { authorization: `Bearer ${meta.callbackToken}`, 'content-type': 'application/json', accept: 'application/json', [SIGNATURE_HEADER]: signBody(key, body) },
                body,
            }, { timeoutMs, maxBytes: 64 * 1024 });
            text = await res.text();
        } catch { throw unverified('request failed'); }
        if (!safeEqual(res.headers.get(SIGNATURE_HEADER) || '', signBody(key, `${nonce}.${text}`))) throw unverified(`unsigned HTTP ${res.status}`);
        let answer;
        try { answer = JSON.parse(text); } catch { throw unverified('invalid body'); }
        if (res.status === 423 || res.status === 410) throw denied(typeof answer?.reason === 'string' ? answer.reason.slice(0, 80) : 'denied');
        if (res.status !== 200 || answer?.verified !== true || answer.nonce !== nonce || answer.operation !== ctx.operation
            || answer.uuid !== ctx.uuid || answer.generation !== ctx.generation
            || (answer.botId != null && answer.botId !== (ctx.botId || null))) throw unverified('answer does not match the request');
        const { nonce: _nonce, ...proof } = answer;
        return proof;
    }

    // LF-100582: woken utterances go to the platform's assistant (organiser's tools) first.
    const askPlatformAssistant = deps.askPlatformAssistant
        || ((meta, req) => askAssistant(meta, req, { key, fetchImpl }));

    return { ...deps, verifyCaptureAuthority, askPlatformAssistant,
        attachWorker(value) {
            worker = value;
            const running = new Set();
            const tick = () => {
                for (const meeting of worker.meetings.values()) {
                    const control = meeting.captureControl;
                    if (!control || running.has(control)) continue;
                    running.add(control);
                    const check = control.grant ? control.renew() : control.checkAwaiting();
                    Promise.resolve(check).catch(() => {}).finally(() => running.delete(control));
                }
            };
            const timer = setInterval(tick, intervalMs);
            timer.unref?.();
            const close = worker.close.bind(worker);
            worker.close = async () => { clearInterval(timer); await close(); };
            worker.authorityTick = tick;
            deps.attachWorker?.(value);
        },
    };
}

/** Production wiring: on when the worker knows the platform (callback origins) and its token. */
export function platformAuthorityConfigured(c = config) {
    return typeof c.workerToken === 'string' && c.workerToken.length >= 16 && c.callbackOrigins.length > 0;
}
