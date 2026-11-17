// LF-100582 (André 30/10): «Mida, cria uma proposta de seguro para o João Teste». The worker never calls
// a model with tools itself: it forwards what was said to the platform, which runs the chat's own tool
// loop as the meeting organiser and answers with the text to speak.
//   POST <callback_url>/assistant  {uuid, generation, bot_id, nonce, text, speaker, follow_up, heard_at}
//   Authorization: Bearer <meeting callback_token>
//   X-Mida-Meet-Signature: hex HMAC-SHA256(MIDA_MEET_WORKER_TOKEN, body)
// Same door as /authority (lib/platform-authority.js): only a 200 signed over `<nonce>.<body>` for this
// request counts. Anything else is "unavailable" and the caller falls back to the KB answer.
import crypto from 'node:crypto';
import { config } from './config.js';
import { request } from './http.js';
import { SIGNATURE_HEADER, signBody } from './platform-authority.js';

const LOCAL_HOST = /^(localhost|127\.0\.0\.1)$/;
const unavailable = (why) => Object.assign(new Error(`platform assistant unavailable: ${why}`), { code: 'assistant_unavailable' });
const safeEqual = (a, b) => typeof a === 'string' && typeof b === 'string' && a.length === b.length
    && crypto.timingSafeEqual(Buffer.from(a), Buffer.from(b));
const clip = (s, n) => (typeof s === 'string' ? s.slice(0, n) : '');

/** @returns {Promise<{handled: boolean, reply: string, links: {label: string, url: string}[], awaitingConfirmation: boolean, expiresAt: string|null, executed: string[], reason: string|null}>} */
export async function askAssistant(meta, { text, speaker = null, followUp = false, heardAt = null }, { key = config.workerToken, fetchImpl = globalThis.fetch, timeoutMs = 75000 } = {}) {
    if (typeof key !== 'string' || key.length < 16) throw unavailable('no worker token');
    if (typeof meta?.callbackUrl !== 'string' || typeof meta.callbackToken !== 'string' || !meta.callbackToken || !meta.uuid) throw unavailable('no callback');
    const target = new URL(meta.callbackUrl);
    const local = target.protocol === 'http:' && config.allowHttp && LOCAL_HOST.test(target.hostname);
    if (fetchImpl === globalThis.fetch && !local && (target.protocol !== 'https:' || !config.callbackOrigins.includes(target.origin))) throw unavailable('callback origin not allowed');
    target.pathname = `${target.pathname.replace(/\/$/, '')}/assistant`;
    const nonce = crypto.randomBytes(24).toString('base64url');
    const body = JSON.stringify({ uuid: meta.uuid, generation: meta.generation || null, bot_id: meta.botId || null, nonce,
        text: clip(String(text || ''), 1000), speaker: speaker ? clip(String(speaker), 120) : null, follow_up: !!followUp,
        // When it was heard: the platform refuses a «sim» heard before its question.
        heard_at: Number.isFinite(heardAt) ? new Date(heardAt).toISOString() : null });
    let res, raw;
    try {
        res = await request(fetchImpl, target.href, {
            method: 'POST',
            headers: { authorization: `Bearer ${meta.callbackToken}`, 'content-type': 'application/json', accept: 'application/json', [SIGNATURE_HEADER]: signBody(key, body) },
            body,
        }, { timeoutMs, maxBytes: 64 * 1024 });
        raw = await res.text();
    } catch { throw unavailable('request failed'); }
    if (!safeEqual(res.headers.get(SIGNATURE_HEADER) || '', signBody(key, `${nonce}.${raw}`))) throw unavailable(`unsigned HTTP ${res.status}`);
    let answer;
    try { answer = JSON.parse(raw); } catch { throw unavailable('invalid body'); }
    if (res.status !== 200 || answer?.nonce !== nonce || answer.uuid !== meta.uuid) throw unavailable(`HTTP ${res.status} ${clip(answer?.reason, 60)}`);
    return {
        handled: answer.handled === true,
        reply: clip(answer.reply, 1200),
        links: Array.isArray(answer.links) ? answer.links.filter((l) => typeof l?.url === 'string').slice(0, 5).map((l) => ({ label: clip(l.label, 120), url: clip(l.url, 500) })) : [],
        awaitingConfirmation: answer.awaiting_confirmation === true,
        expiresAt: typeof answer.expires_at === 'string' ? answer.expires_at : null,
        executed: Array.isArray(answer.executed) ? answer.executed.filter((r) => typeof r === 'string').slice(0, 5) : [],
        reason: typeof answer.reason === 'string' ? clip(answer.reason, 80) : null,
    };
}
