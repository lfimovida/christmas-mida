// LF-1843 — the doorway's logic, free of the OpenClaw SDK so it runs under node:test with no network.
import { createHmac, randomBytes, timingSafeEqual } from 'node:crypto';

export const BUSY = 'A Mida está ocupada, tente daqui a pouco.';
export const TIMEOUT_MS = 60_000;
export const SIGNATURE_HEADER = 'X-Mida-Channel-Signature';

export const hmac = (key, data) => createHmac('sha256', key).update(data).digest('hex');

/** Constant-time compare of two strings. */
export function sameHex(a, b) {
  const x = Buffer.from(String(a), 'utf8');
  const y = Buffer.from(String(b), 'utf8');
  return x.length === y.length && timingSafeEqual(x, y);
}

export const newNonce = () => randomBytes(18).toString('base64url');

/** The JSON body the platform expects. `account` is the channel-scoped sender id. */
export function buildBody({ channel, account, messageId, text, nonce = newNonce(), sentAt = new Date() }) {
  return JSON.stringify({
    channel,
    account: String(account),
    message_id: String(messageId ?? ''),
    text,
    // Only DMs reach ask() (index.js); the platform refuses a body without this signed flag.
    direct: true,
    nonce,
    sent_at: sentAt.toISOString(),
  });
}

/**
 * Forward one message to Mida and return the text to send back. NEVER throws and never returns
 * undefined: any failure (timeout, HTTP error, bad or missing signature, bad JSON) is the fixed
 * BUSY text, so the message never falls through to a model.
 */
export async function ask({ url, key, channel, account, messageId, text, fetchImpl = fetch, timeoutMs = TIMEOUT_MS }) {
  const abort = new AbortController();
  const timer = setTimeout(() => abort.abort(new Error('timeout')), timeoutMs);
  try {
    if (!url || !key) return BUSY;
    const nonce = newNonce();
    const body = buildBody({ channel, account, messageId, text, nonce });
    const res = await fetchImpl(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', [SIGNATURE_HEADER]: hmac(key, body) },
      body,
      signal: abort.signal,
    });
    const raw = await res.text();
    if (!res.ok) return BUSY;
    // The answer is good only if the platform signed it over `<nonce>.<body>` for THIS request.
    const signature = res.headers.get(SIGNATURE_HEADER) ?? '';
    if (!sameHex(signature, hmac(key, `${nonce}.${raw}`))) return BUSY;
    const reply = JSON.parse(raw)?.reply;
    return typeof reply === 'string' && reply.trim() !== '' ? reply : BUSY;
  } catch {
    return BUSY;
  } finally {
    clearTimeout(timer);
  }
}
