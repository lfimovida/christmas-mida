import dns from 'node:dns';
import https from 'node:https';
import http from 'node:http';
import net from 'node:net';
import { Readable } from 'node:stream';
import { config } from './config.js';

const specialIpv6 = new net.BlockList();
for (const [address, prefix] of [['2001::', 23], ['2001:db8::', 32], ['2002::', 16], ['3fff::', 20]]) specialIpv6.addSubnet(address, prefix, 'ipv6');

export function isPublicAddress(address) {
    if (net.isIPv4(address)) {
        const [a, b, c] = address.split('.').map(Number);
        return !(a === 0 || a === 10 || a === 127 || a >= 224 || (a === 169 && b === 254)
            || (a === 172 && b >= 16 && b <= 31) || (a === 192 && (b === 168 || (b === 0 && (c === 0 || c === 2)) || (b === 88 && c === 99)))
            || (a === 100 && b >= 64 && b <= 127) || (a === 198 && (b === 18 || b === 19))
            || (a === 198 && b === 51 && c === 100) || (a === 203 && b === 0 && c === 113));
    }
    if (!net.isIPv6(address)) return false;
    const first = Number.parseInt(address.split(':')[0] || '0', 16);
    // Ordinary global unicast only: no mapped IPv4, NAT64, local or transition space.
    return (first & 0xe000) === 0x2000 && !specialIpv6.check(address, 'ipv6');
}

export async function validatedAddresses(host, { lookup = dns.lookup } = {}) {
    const literal = host.replace(/^\[|\]$/g, '');
    if (net.isIP(literal)) return isPublicAddress(literal) ? [literal] : [];
    const rows = await new Promise((resolve, reject) => lookup(host, { all: true, verbatim: true },
        (error, addresses) => error ? reject(new Error('destination DNS unavailable')) : resolve(addresses || [])));
    return rows.length && rows.every(({ address }) => isPublicAddress(address)) ? rows.map(({ address }) => address) : [];
}

const localHttp = (u) => config.allowHttp && u.protocol === 'http:' && /^(localhost|127\.0\.0\.1|\[::1\])$/i.test(u.hostname);
const origin = (value) => { try { return new URL(value).origin; } catch { return null; } };

export function destinationAllowed(value) {
    try {
        const u = new URL(value);
        if (u.username || u.password || u.hash) return false;
        if (localHttp(u)) return true;
        if (u.protocol !== 'https:' || (u.port && u.port !== '443')) return false;
        return config.callbackOrigins.includes(u.origin) || config.mediaHosts.includes(u.hostname.toLowerCase())
            || u.origin === origin(config.recall.base) || u.origin === origin(config.azure.endpoint)
            // LF-101133: the second chat provider, only when it is fully configured.
            || (Boolean(config.chatFallback?.baseUrl && config.chatFallback.key && config.chatFallback.model) && u.origin === origin(config.chatFallback.baseUrl));
    } catch { return false; }
}

/** Resolve once; connect only to those addresses, preserving TLS hostname verification. */
export async function pinnedFetch(value, options = {}, { lookup = dns.lookup, requestImpl } = {}) {
    if (!destinationAllowed(value)) throw new Error('destination not allowed');
    const u = new URL(value);
    const addresses = localHttp(u) ? [u.hostname === '[::1]' ? '::1' : '127.0.0.1'] : await validatedAddresses(u.hostname, { lookup });
    if (options.signal?.aborted) throw new Error('external request aborted');
    if (!addresses.length) throw new Error('destination address not allowed');
    return new Promise((resolve, reject) => {
        const req = (requestImpl || (u.protocol === 'https:' ? https.request : http.request))({
            protocol: u.protocol, hostname: u.hostname.replace(/^\[|\]$/g, ''), port: u.port || (u.protocol === 'https:' ? 443 : 80),
            path: u.pathname + u.search, method: options.method || 'GET', headers: options.headers,
            servername: net.isIP(u.hostname.replace(/^\[|\]$/g, '')) ? undefined : u.hostname,
            // Do not inherit an insecure TLS default from the parent process.
            rejectUnauthorized: true,
            agent: false, signal: options.signal,
            lookup: (_host, lookupOptions, callback) => {
                const rows = addresses.map((address) => ({ address, family: net.isIP(address) }));
                if (lookupOptions.all) callback(null, rows);
                else callback(null, rows[0].address, rows[0].family);
            },
        }, (res) => {
            if (res.statusCode >= 300 && res.statusCode < 400) {
                res.destroy(); reject(new Error('redirects are not allowed')); return;
            }
            const headers = new Headers();
            for (const [name, value] of Object.entries(res.headers)) {
                for (const v of Array.isArray(value) ? value : [value]) if (v != null) headers.append(name, v);
            }
            const noBody = options.method === 'HEAD' || [204, 205, 304].includes(res.statusCode);
            if (noBody) res.resume();
            resolve(new Response(noBody ? null : Readable.toWeb(res), { status: res.statusCode, headers }));
        });
        req.on('error', () => reject(new Error('external request failed')));
        req.end(options.body);
    });
}

/** Deadline covers DNS, headers AND consumption, even if an injected fake ignores AbortSignal. */
export async function consumeResponse(fetchImpl, url, options, { timeoutMs = 15000 } = {}, consume) {
    const ctrl = new AbortController();
    let expired;
    const deadline = new Promise((_, reject) => { expired = reject; });
    const timer = setTimeout(() => { expired(new Error('external request deadline exceeded')); ctrl.abort(); }, timeoutMs);
    let res;
    try {
        const transport = fetchImpl === globalThis.fetch ? pinnedFetch : fetchImpl;
        res = await Promise.race([transport(url, { ...options, signal: ctrl.signal, redirect: 'manual' }), deadline]);
        if (res.status >= 300 && res.status < 400) throw new Error('redirects are not allowed');
        return await Promise.race([consume(res, ctrl.signal), deadline]);
    } finally {
        clearTimeout(timer);
        ctrl.abort();
        if (res?.body && !res.body.locked) await res.body.cancel().catch(() => {});
    }
}

export async function request(fetchImpl, url, options = {}, { timeoutMs = 15000, maxBytes = 16 * 1024 * 1024 } = {}) {
    return consumeResponse(fetchImpl, url, options, { timeoutMs }, async (res, signal) => {
        if (!res.body) return res;
        const reader = res.body.getReader(); let total = 0; const chunks = [];
        signal.addEventListener('abort', () => { reader.cancel().catch(() => {}); }, { once: true });
        for (;;) {
            const { done, value } = await reader.read(); if (done) break;
            total += value.byteLength;
            if (total > maxBytes) { await reader.cancel(); throw new Error(`response exceeds ${maxBytes} bytes`); }
            chunks.push(Buffer.from(value));
        }
        return new Response(Buffer.concat(chunks), { status: res.status, headers: res.headers });
    });
}

export function mediaUrlAllowed(value) {
    try {
        const u = new URL(value);
        return u.protocol === 'https:' && !u.username && !u.password && !u.hash && (!u.port || u.port === '443')
            && !/^(localhost|metadata)/i.test(u.hostname)
            && (!net.isIP(u.hostname.replace(/^\[|\]$/g, '')) || isPublicAddress(u.hostname.replace(/^\[|\]$/g, '')));
    } catch { return false; }
}

/** Media policy; DNS is validated within the pinned transport's deadline. */
export async function mediaUrlResolvedAllowed(value) {
    return mediaUrlAllowed(value) && config.mediaHosts.includes(new URL(value).hostname.toLowerCase());
}
