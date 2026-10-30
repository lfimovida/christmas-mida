// LF-1560 (fatia 2) — the session browser's only way out: a forward proxy that
// lets through the portal hosts and refuses everything else.
//
// The session Chrome is started with --proxy-server pointing here (and
// --proxy-bypass-list=<-loopback>, so not even localhost skips it). In the
// container deployment the session container sits on an internal network
// whose only reachable peer is this proxy; locally (tests, dev) the proxy is
// in-process on 127.0.0.1.
//
// Rules: an entry is either an exact "host" / "host:port" or a ".suffix"
// (any subdomain). Without a port only 443 is allowed. IP literals pass only
// when listed exactly (the tests' 127.0.0.1:<port> mocks). Logged: the host
// and the decision, never a path or a byte of the traffic (CONNECT is a
// tunnel: the proxy cannot see inside TLS anyway).
//
// LOW-9 (review of #805): a name is resolved HERE, and the proxy refuses it
// when any of its addresses is loopback, private, link-local, CGNAT,
// multicast or unspecified (so an allowlisted name pointed at 127.0.0.1 or at
// 169.254.169.254 goes nowhere), then connects to the address it checked
// (no second lookup to rebind). Only an exactly listed IP literal may be
// internal: the tests' 127.0.0.1:<port> mocks.
import dns from 'node:dns/promises';
import http from 'node:http';
import net from 'node:net';

const INTERNAL = new net.BlockList();
for (const [a, n] of [['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15], ['224.0.0.0', 3]]) INTERNAL.addSubnet(a, n, 'ipv4');
for (const [a, n] of [['::', 128], ['::1', 128], ['fc00::', 7], ['fe80::', 10], ['ff00::', 8], ['64:ff9b::', 96]]) INTERNAL.addSubnet(a, n, 'ipv6');

export function isInternalAddress(ip) {
    const v = net.isIP(ip);
    if (v === 0) return true;
    const m = /^::ffff:(\d+\.\d+\.\d+\.\d+)$/i.exec(ip);
    if (m) return INTERNAL.check(m[1], 'ipv4');
    return INTERNAL.check(ip, v === 6 ? 'ipv6' : 'ipv4');
}

/** The address to connect to for an allowed host, or null (internal / unresolvable). */
export async function resolveAllowed(host, lookup = (h) => dns.lookup(h, { all: true, verbatim: true })) {
    host = String(host || '').replace(/^\[|\]$/g, '');
    if (net.isIP(host) !== 0) return host; // isAllowed() already demanded an exact listing
    let addrs;
    try {
        addrs = await lookup(host);
    } catch {
        return null;
    }
    if (!addrs || !addrs.length || addrs.some((a) => isInternalAddress(a.address))) return null;
    return addrs[0].address;
}

export const DEFAULT_ALLOWED_HOSTS = Object.freeze([
    '.portaldasfinancas.gov.pt',
    'www.acesso.gov.pt',
    'acesso.gov.pt',
    '.seg-social.pt',
    // Chave Móvel Digital / Cartão de Cidadão steps of the login pages
    '.autenticacao.gov.pt',
]);

export function parseAllowList(spec) {
    if (Array.isArray(spec)) return spec.map((s) => String(s).trim().toLowerCase()).filter(Boolean);
    return String(spec || '')
        .split(',')
        .map((s) => s.trim().toLowerCase())
        .filter(Boolean);
}

/** Exact host:port entries for a resolveHosts() map (tests: the mock's origins). */
export function allowListForHosts(hosts) {
    return [...new Set(Object.values(hosts).map((o) => new URL(o).host.toLowerCase()))];
}

export function isAllowed(host, port, allow) {
    host = String(host || '').toLowerCase().replace(/^\[|\]$/g, '');
    port = Number(port);
    if (!host || !Number.isInteger(port) || port <= 0 || port > 65535) return false;
    const ipLiteral = net.isIP(host) !== 0;
    for (const rule of allow) {
        const [rHost, rPort] = rule.startsWith('[') ? [rule, undefined] : rule.split(':');
        const wantPort = rPort ? Number(rPort) : 443;
        if (port !== wantPort) continue;
        if (rHost.startsWith('.')) {
            if (!ipLiteral && (host.endsWith(rHost) || host === rHost.slice(1))) return true;
        } else if (host === rHost) {
            return true;
        }
    }
    return false;
}

/**
 * @returns {Promise<{url: string, port: number, denied: Array<{host:string,port:number}>, close(): Promise<void>}>}
 */
export async function startEgressProxy({ allow, host = '127.0.0.1', port = 0, log = () => {}, lookup = undefined }) {
    const denied = [];
    const deny = (h, p) => {
        denied.push({ host: h, port: p });
        log('egress_denied', { step: `${h}:${p}` });
    };
    const server = http.createServer(async (req, res) => {
        // plain-http proxying (absolute URI): only the tests' http mocks
        let target;
        try {
            target = new URL(req.url);
        } catch {
            res.writeHead(400).end();
            return;
        }
        const tPort = Number(target.port || (target.protocol === 'https:' ? 443 : 80));
        if (target.protocol !== 'http:' || !isAllowed(target.hostname, tPort, allow)) {
            deny(target.hostname, tPort);
            res.writeHead(403, { 'content-type': 'text/plain' }).end('blocked');
            return;
        }
        req.pause();
        const addr = await resolveAllowed(target.hostname, lookup);
        if (!addr) {
            deny(target.hostname, tPort);
            res.writeHead(403, { 'content-type': 'text/plain' }).end('blocked');
            return;
        }
        const headers = { ...req.headers };
        delete headers['proxy-connection'];
        delete headers['proxy-authorization'];
        const up = http.request(
            { host: addr, port: tPort, method: req.method, path: target.pathname + target.search, headers },
            (upRes) => {
                res.writeHead(upRes.statusCode || 502, upRes.headers);
                upRes.on('error', () => res.destroy());
                upRes.pipe(res);
            },
        );
        up.on('error', () => {
            if (!res.headersSent) res.writeHead(502);
            res.end();
        });
        // a killed browser resets its sockets: never an uncaught error
        req.on('error', () => up.destroy());
        res.on('error', () => up.destroy());
        req.pipe(up);
    });
    const sockets = new Set();
    server.on('clientError', (err, socket) => socket.destroy());
    server.on('connection', (s) => {
        s.on('error', () => {});
        sockets.add(s);
        s.on('close', () => sockets.delete(s));
    });
    server.on('connect', async (req, client, head) => {
        const m = /^([^:\s]+|\[[^\]]+\]):(\d{1,5})$/.exec(String(req.url || ''));
        const h = m ? m[1].replace(/^\[|\]$/g, '') : '';
        const p = m ? Number(m[2]) : 0;
        if (!m || !isAllowed(h, p, allow)) {
            deny(h || '<invalid>', p);
            client.end('HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n');
            return;
        }
        client.on('error', () => {});
        const addr = await resolveAllowed(h, lookup);
        if (!addr) {
            deny(h, p);
            client.end('HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n');
            return;
        }
        const up = net.connect(p, addr, () => {
            client.write('HTTP/1.1 200 Connection Established\r\n\r\n');
            if (head && head.length) up.write(head);
            up.pipe(client);
            client.pipe(up);
        });
        sockets.add(up);
        up.on('close', () => sockets.delete(up));
        up.on('error', () => client.destroy());
        client.on('error', () => up.destroy());
    });
    await new Promise((r) => server.listen(port, host, r));
    const addr = server.address();
    return {
        url: `http://${host}:${addr.port}`,
        port: addr.port,
        denied,
        async close() {
            for (const s of sockets) s.destroy();
            await new Promise((r) => server.close(r));
        },
    };
}
