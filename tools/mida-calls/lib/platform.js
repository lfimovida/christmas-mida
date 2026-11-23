// LF-100390 — one Mida turn through the platform's channel doorway (LF-1843,
// POST /mida/channel/inbound): signed with the doorway key, channel «phone», account = caller
// number. The platform answers as the user LINKED to that number, read-only, with the same
// tools and permissions as in the platform (MidaChannelInboundController).
import crypto from 'node:crypto';

export const SIGNATURE_HEADER = 'X-Mida-Channel-Signature';

export function createPlatformClient({ url, doorwayKey, timeoutMs = 60000, fetchImpl = fetch, now = () => new Date() }) {
    const sign = (s) => crypto.createHmac('sha256', doorwayKey).update(s, 'utf8').digest('hex');

    /** POST a signed body; → { status, data } once the answer's own signature checks out. */
    async function signedPost(path, payload) {
        const nonce = crypto.randomBytes(18).toString('base64url');
        const body = JSON.stringify({ ...payload, nonce, sent_at: now().toISOString() });
        const res = await fetchImpl(`${url}${path}`, {
            method: 'POST',
            headers: { 'content-type': 'application/json', accept: 'application/json', [SIGNATURE_HEADER]: sign(body) },
            body,
            signal: AbortSignal.timeout(timeoutMs),
        });
        const raw = await res.text();
        // Every answer after our signature is signed over «<nonce>.<body>»: an unsigned or
        // mis-signed answer (a proxy page, a wrong host) is never read aloud.
        const got = String(res.headers.get(SIGNATURE_HEADER) ?? '');
        const want = sign(`${nonce}.${raw}`);
        if (got.length !== want.length || !crypto.timingSafeEqual(Buffer.from(got), Buffer.from(want))) {
            throw new Error(`platform answer not signed (HTTP ${res.status})`);
        }
        return { status: res.status, data: JSON.parse(raw) };
    }

    /** Staff turn → { reply } on success; throws on transport/signature errors (the call says a fallback line). */
    async function turn({ account, text, callId }) {
        const { status, data } = await signedPost('/mida/channel/inbound', {
            channel: 'phone',
            account,
            message_id: `call-${callId}-${crypto.randomBytes(4).toString('hex')}`.slice(0, 191),
            text: text.slice(0, 4000),
            direct: true, // a phone call is always one person talking to Mida
        });
        if (status !== 200 || typeof data.reply !== 'string') throw new Error(`platform error ${data.error ?? status}`);
        return { reply: data.reply };
    }

    // LF-101089 — the client path (/mida/phone/*). The worker never learns a name or a process:
    // lookup → { match, call_ref, can_verify }, verify → { verified, tries_left, locked, invalid? }.
    async function lookup({ account }) {
        const { status, data } = await signedPost('/mida/phone/lookup', { channel: 'phone', account });
        if (status !== 200 || typeof data.call_ref !== 'string') throw new Error(`platform error ${data.error ?? status}`);
        return data;
    }

    async function verify({ account, callRef, digits }) {
        const { status, data } = await signedPost('/mida/phone/verify', { channel: 'phone', account, call_ref: callRef, digits });
        if (status !== 200 || typeof data.verified !== 'boolean') throw new Error(`platform error ${data.error ?? status}`);
        return data;
    }

    async function clientTurn({ account, callRef, text }) {
        const { status, data } = await signedPost('/mida/phone/turn', { channel: 'phone', account, call_ref: callRef, text: text.slice(0, 2000) });
        if (status !== 200 || typeof data.reply !== 'string') throw new Error(`platform error ${data.error ?? status}`);
        return { reply: data.reply };
    }

    async function end({ account, callRef }) {
        await signedPost('/mida/phone/end', { channel: 'phone', account, call_ref: callRef });
    }

    return { turn, lookup, verify, clientTurn, end };
}
