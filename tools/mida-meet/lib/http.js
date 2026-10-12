/** Deadline covers headers AND consumption, including providers that ignore AbortSignal. */
export async function consumeResponse(fetchImpl, url, options, { timeoutMs = 15000 } = {}, consume) {
    const ctrl = new AbortController();
    let expired;
    const deadline = new Promise((_, reject) => { expired = reject; });
    const timer = setTimeout(() => { ctrl.abort(); expired(new Error('external request deadline exceeded')); }, timeoutMs);
    try {
        const res = await Promise.race([fetchImpl(url, { ...options, signal: ctrl.signal, redirect: 'manual' }), deadline]);
        if (res.status >= 300 && res.status < 400) throw new Error('redirects are not allowed');
        return await Promise.race([consume(res, ctrl.signal), deadline]);
    } finally { clearTimeout(timer); }
}

export async function request(fetchImpl, url, options = {}, { timeoutMs = 15000, maxBytes = 16 * 1024 * 1024 } = {}) {
    return consumeResponse(fetchImpl, url, options, { timeoutMs }, async (res, signal) => {
        if (!res.body) return res;
        const reader = res.body.getReader(); let total = 0; const chunks = [];
        signal.addEventListener('abort', () => { reader.cancel().catch(() => {}); }, { once: true });
        for (;;) {
            const { done, value } = await reader.read(); if (done) break;
            total += value.byteLength; if (total > maxBytes) { await reader.cancel(); throw new Error(`response exceeds ${maxBytes} bytes`); }
            chunks.push(Buffer.from(value));
        }
        return new Response(Buffer.concat(chunks), { status: res.status, headers: res.headers });
    });
}

export function mediaUrlAllowed(value) {
    try {
        const u = new URL(value);
        return u.protocol === 'https:' && !u.username && !u.password
            && !/^(localhost|127\.|0\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.|169\.254\.|100\.100\.100\.200|\[?(::1|fe80:|f[cd][0-9a-f]{2}:)|metadata)/i.test(u.hostname);
    } catch { return false; }
}
