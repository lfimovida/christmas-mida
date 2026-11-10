// LF-1560 (fatia 2) — the shared-secret signatures between Laravel and the
// stream service, and the one-time stream tickets the client's browser shows.
//
// Request signature (both directions):
//   X-Portal-Robot-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256(secret, "<t>.<METHOD>.<path>.<body>")>
// accepted for ±300 s. Same scheme as App\Services\PortalRobot\PortalRobotSigner.
//
// Ticket: "<base64url(JSON {sid, exp, n, tab})>.<hex HMAC-SHA256(secret, "ticket.<payload>")>",
// minted by Laravel for the page, valid until exp (unix seconds), used once.
import crypto from 'node:crypto';

export const SIGNATURE_HEADER = 'x-portal-robot-signature';
export const MAX_SKEW_SECONDS = 300;

const hmac = (secret, data) => crypto.createHmac('sha256', secret).update(data).digest('hex');

function safeEqualHex(a, b) {
    if (typeof a !== 'string' || typeof b !== 'string' || a.length !== b.length || !/^[a-f0-9]+$/.test(a)) return false;
    return crypto.timingSafeEqual(Buffer.from(a, 'hex'), Buffer.from(b, 'hex'));
}

/**
 * LF-100699: the key portal-stream and portal-launcher sign their requests with.
 * Derived from the shared secret, so nothing new has to be configured, and a
 * signature for the launcher is never valid against Laravel or the stream API.
 */
export function launcherKey(secret) {
    return hmac(secret, 'portal-launcher.v1');
}

export function signRequest(secret, method, path, body, now = Date.now()) {
    const t = Math.floor(now / 1000);
    return `t=${t},v1=${hmac(secret, `${t}.${method.toUpperCase()}.${path}.${body}`)}`;
}

export function verifyRequest(secret, header, method, path, body, now = Date.now()) {
    const m = /^t=(\d{1,12}),v1=([a-f0-9]{64})$/.exec(String(header || ''));
    if (!m) return false;
    const t = Number(m[1]);
    if (Math.abs(Math.floor(now / 1000) - t) > MAX_SKEW_SECONDS) return false;
    return safeEqualHex(m[2], hmac(secret, `${t}.${method.toUpperCase()}.${path}.${body}`));
}

const b64url = (buf) => Buffer.from(buf).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

/** Tests and tools only: Laravel mints the real tickets. */
export function mintTicket(secret, sid, ttlSeconds = 60, now = Date.now(), tab = 'a'.repeat(16)) {
    const payload = b64url(JSON.stringify({ sid, exp: Math.floor(now / 1000) + ttlSeconds, n: crypto.randomBytes(12).toString('hex'), tab }));
    return `${payload}.${hmac(secret, `ticket.${payload}`)}`;
}

/** {sid, exp, n} or null. Does not check single use: the server keeps the used nonces. */
export function verifyTicket(secret, ticket, now = Date.now()) {
    // LF-100690: the ticket comes from untrusted JSON; String() on an object such as
    // {"toString":1} throws, so anything but a string is refused before touching it
    if (typeof ticket !== 'string') return null;
    const parts = ticket.split('.');
    if (parts.length !== 2 || parts[0].length > 400) return null;
    const [payload, sig] = parts;
    if (!safeEqualHex(sig, hmac(secret, `ticket.${payload}`))) return null;
    let data;
    try {
        data = JSON.parse(Buffer.from(payload.replace(/-/g, '+').replace(/_/g, '/'), 'base64').toString('utf8'));
    } catch {
        return null;
    }
    if (!data || typeof data.sid !== 'string' || typeof data.n !== 'string' || !Number.isInteger(data.exp)) return null;
    if (data.exp < Math.floor(now / 1000)) return null;
    return data;
}
