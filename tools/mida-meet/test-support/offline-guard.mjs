// Explicit preload for local validation. Never used by the production server.
// Reject non-loopback TCP and DNS before any connection; inherited by test subprocesses.
import net from 'node:net';
import dns from 'node:dns';
import dgram from 'node:dgram';
import { syncBuiltinESMExports } from 'node:module';

for (const key of ['RECALL_API_KEY', 'MIDA_AZURE_API_KEY', 'MIDA_CHAT_FALLBACK_API_KEY', 'MIDA_SPEECH_KEY', 'MIDA_IMAP_PASSWORD', 'MIDA_MEET_WORKER_TOKEN', 'WEBHOOK_SECRET']) delete process.env[key];
process.env.MIDA_MEET_INVITES = '0';
const loopback = (host) => ['localhost', '127.0.0.1', '::1', '[::1]'].includes(String(host).toLowerCase());
const connect = net.Socket.prototype.connect;
net.Socket.prototype.connect = function (...args) {
    const first = Array.isArray(args[0]) ? args[0][0] : args[0];
    const host = typeof first === 'object' ? (first.host || first.hostname || 'localhost') : (typeof args[1] === 'string' ? args[1] : 'localhost');
    if (!loopback(host)) throw new Error('offline validation: non-loopback TCP refused');
    return connect.apply(this, args);
};
const lookup = dns.lookup;
dns.lookup = function (host, ...args) {
    if (!loopback(host)) throw new Error('offline validation: non-loopback DNS refused');
    return lookup.call(this, host, ...args);
};
const promiseLookup = dns.promises.lookup;
dns.promises.lookup = async function (host, ...args) {
    if (!loopback(host)) throw new Error('offline validation: non-loopback DNS refused');
    return promiseLookup.call(this, host, ...args);
};
for (const method of ['resolve', 'resolve4', 'resolve6', 'resolveAny', 'resolveCaa', 'resolveCname', 'resolveMx', 'resolveNaptr', 'resolveNs', 'resolvePtr', 'resolveSoa', 'resolveSrv', 'resolveTxt', 'reverse']) {
    const refuse = () => { throw new Error('offline validation: DNS resolver refused'); };
    if (dns[method]) dns[method] = refuse;
    if (dns.promises[method]) dns.promises[method] = refuse;
    if (dns.Resolver.prototype[method]) dns.Resolver.prototype[method] = refuse;
    if (dns.promises.Resolver.prototype[method]) dns.promises.Resolver.prototype[method] = refuse;
}
// Worker tests have no UDP requirement; reject it rather than allow an alternate egress path.
dgram.Socket.prototype.send = () => { throw new Error('offline validation: UDP refused'); };
syncBuiltinESMExports();
