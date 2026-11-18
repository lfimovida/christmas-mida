// LF-100390 — one Mida turn through the platform's channel doorway (LF-1843,
// POST /mida/channel/inbound): signed with the doorway key, channel «phone», account = caller
// number. The platform answers as the user LINKED to that number, read-only, with the same
// tools and permissions as in the platform (MidaChannelInboundController).
import crypto from 'node:crypto';

export const SIGNATURE_HEADER = 'X-Mida-Channel-Signature';

export function createPlatformClient({ url, doorwayKey, timeoutMs = 60000, fetchImpl = fetch, now = () => new Date() }) {
    const sign = (s) => crypto.createHmac('sha256', doorwayKey).update(s, 'utf8').digest('hex');

    /** → { reply } on success; throws on transport/signature errors (the call says a fallback line). */
    async function turn({ account, text, callId }) {
        const nonce = crypto.randomBytes(18).toString('base64url');
        const body = JSON.stringify({
            channel: 'phone',
            account,
            message_id: `call-${callId}-${crypto.randomBytes(4).toString('hex')}`.slice(0, 191),
            text: text.slice(0, 4000),
            direct: true, // a phone call is always one person talking to Mida
            nonce,
            sent_at: now().toISOString(),
        });
        const res = await fetchImpl(`${url}/mida/channel/inbound`, {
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
        const data = JSON.parse(raw);
        if (res.status !== 200 || typeof data.reply !== 'string') throw new Error(`platform error ${data.error ?? res.status}`);
        return { reply: data.reply };
    }

    return { turn };
}
