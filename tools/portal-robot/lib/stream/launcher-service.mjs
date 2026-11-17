// LF-100699 — the portal launcher: the only container with the Docker socket.
//
// portal-stream talks to the internet (the client's screen on /ws), so it must
// not hold the socket: a bug there would mean root on the host. This service
// has no public route and does only the four things a session needs, each one
// signed by portal-stream (launcherKey of the shared secret):
//
//   POST   /sessions            {name, instance}  start a session container   → 201 {name}
//   GET    /sessions/<name>/ip                    its address on the session network → 200 {ip|null}
//   DELETE /sessions/<name>                       remove it (only a labelled session container) → 204
//   POST   /reap                {instance}        startup clean-up (reapOrphanContainers) → 200 {count}
//   GET    /healthz                               unsigned → 200 {ok:true} | 503 {ok:false}
//
// The health check asks Docker for the session image and network (cached a few
// seconds: it is reachable through the public /healthz of portal-stream), so a
// launcher without the socket, the image or the network never looks healthy.
// At most `maxSessions` session containers live at once, whoever asks: a
// compromised portal-stream holds the key, and must not be able to fill the
// host's memory with session browsers.
//
// Image, network, egress proxy, memory, CPUs and lifetime come from this
// service's own configuration, never from the request: whoever reaches it can
// only start the same locked-down session browser the robot already starts.
import { execFile } from 'node:child_process';
import http from 'node:http';
import { promisify } from 'node:util';
import { SESSION_LABEL, SESSION_NAME_RE, containerIp, dockerRunArgs, reapOrphanContainers } from './launcher.mjs';
import { SIGNATURE_HEADER, verifyRequest } from './sign.mjs';
import { makeLogger, safeErrorNote } from '../safe.mjs';

const execFileP = promisify(execFile);
const MAX_BODY = 1024;
const INSTANCE_RE = /^[a-zA-Z0-9_.-]{1,63}$/;

function readBody(req) {
    return new Promise((resolve, reject) => {
        let size = 0;
        const chunks = [];
        req.on('data', (c) => {
            size += c.length;
            if (size > MAX_BODY) {
                reject(new Error('body too large'));
                req.destroy();
                return;
            }
            chunks.push(c);
        });
        req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
        req.on('error', reject);
    });
}

const json = (res, status, body) => {
    res.writeHead(status, { 'content-type': 'application/json' });
    res.end(body === undefined ? '' : JSON.stringify(body));
};

/**
 * @param {{key: string, image: string, network: string, proxyUrl: string, memory?: string, cpus?: string,
 *          maxSeconds?: number, maxSessions?: number, healthTtlMs?: number, docker?: string, run?: Function,
 *          port?: number, host?: string, log?: Function}} o
 */
export async function startLauncherService(o) {
    if (!o.key || !o.image || !o.network || !o.proxyUrl) throw new Error('launcher service needs key, image, network and proxyUrl');
    const log = o.log || makeLogger();
    const docker = o.docker || 'docker';
    const run = o.run || execFileP;
    const memory = o.memory || '768m';
    const cpus = o.cpus || '1';
    const maxSeconds = Number(o.maxSeconds) || 1200;
    const maxSessions = Number(o.maxSessions) || 3;
    const healthTtlMs = o.healthTtlMs ?? 10_000;
    let health = { ok: false, at: -Infinity, pending: null };

    // concurrent callers share one check (in flight or cached)
    function healthy() {
        if (health.pending) return health.pending;
        if (Date.now() - health.at < healthTtlMs) return Promise.resolve(health.ok);
        health.pending = (async () => {
            let ok = true;
            try {
                await Promise.all([
                    run(docker, ['image', 'inspect', o.image], { timeout: 10_000 }),
                    run(docker, ['network', 'inspect', o.network], { timeout: 10_000 }),
                ]);
            } catch {
                ok = false;
            }
            health = { ok, at: Date.now(), pending: null };
            return ok;
        })();
        return health.pending;
    }

    /** The ids of labelled session containers with exactly this name (any state). */
    async function sessionIds(name) {
        const { stdout } = await run(docker, ['ps', '-aq', '--filter', `label=${SESSION_LABEL}`, '--filter', `name=^/${name}$`], { timeout: 10_000 });
        return String(stdout).split('\n').map((s) => s.trim()).filter((s) => /^[a-f0-9]{6,64}$/.test(s));
    }

    async function removeSession(name) {
        const ids = await sessionIds(name);
        if (ids.length) await run(docker, ['rm', '-fv', ...ids], { timeout: 30_000 });
    }

    // One session start at a time: the count and the `docker run` must not interleave,
    // or parallel requests all see room under the cap (validation of #975).
    let queue = Promise.resolve();
    function serialised(task) {
        const result = queue.then(task);
        queue = result.catch(() => {});
        return result;
    }

    async function startSession(req, name, instance) {
        // the caller gave up while this request waited its turn: start nothing nobody tracks
        if (req.socket.destroyed) return [499, { error: 'gone' }];
        // a name already in use is never started over, nor removed on failure (it is someone else's)
        if ((await sessionIds(name)).length) return [409, { error: 'exists' }];
        const { stdout } = await run(docker, ['ps', '-q', '--filter', `label=${SESSION_LABEL}`], { timeout: 10_000 });
        const live = String(stdout).split('\n').filter((s) => s.trim()).length;
        if (live >= maxSessions) {
            log('launcher_refused', { step: 'busy', count: live });
            return [429, { error: 'busy' }];
        }
        const args = dockerRunArgs({ name, network: o.network, image: o.image, proxyUrl: o.proxyUrl, memory, cpus, maxSeconds, instance });
        try {
            await run(docker, args, { timeout: 30_000 });
        } catch (e) {
            // `docker run -d` can create the container and still fail or time out: never leave it behind
            await removeSession(name).catch(() => {});
            throw e;
        }
        log('launcher_started', {});
        return [201, { name }];
    }

    async function handle(req, res) {
        const url = new URL(req.url, 'http://localhost');
        if (req.method === 'GET' && url.pathname === '/healthz') {
            const ok = await healthy();
            return json(res, ok ? 200 : 503, { ok });
        }
        const body = req.method === 'POST' ? await readBody(req) : '';
        if (!verifyRequest(o.key, req.headers[SIGNATURE_HEADER], req.method, url.pathname, body)) {
            log('launcher_refused', { step: 'signature' });
            return json(res, 401, { error: 'signature' });
        }
        let data = {};
        if (body) {
            try {
                data = JSON.parse(body);
            } catch {
                return json(res, 400, { error: 'json' });
            }
            if (!data || typeof data !== 'object' || Array.isArray(data)) return json(res, 400, { error: 'json' });
        }

        if (req.method === 'POST' && url.pathname === '/sessions') {
            const { name, instance } = data;
            if (typeof name !== 'string' || !SESSION_NAME_RE.test(name) || typeof instance !== 'string' || !INSTANCE_RE.test(instance)) {
                return json(res, 400, { error: 'name' });
            }
            const [status, body] = await serialised(() => startSession(req, name, instance));
            return json(res, status, body);
        }

        if (req.method === 'POST' && url.pathname === '/reap') {
            const { instance, before } = data;
            if (typeof instance !== 'string' || !INSTANCE_RE.test(instance)) return json(res, 400, { error: 'instance' });
            // the caller's start time: its own containers created later are live sessions, not leftovers
            if (before !== undefined && !(Number.isInteger(before) && before >= 0 && before <= Date.now() + 60_000)) {
                return json(res, 400, { error: 'before' });
            }
            const count = await reapOrphanContainers({ docker, instance, maxSeconds, run, ownBefore: before ?? Infinity });
            return json(res, 200, { count });
        }

        const m = /^\/sessions\/([^/]+)(\/ip)?$/.exec(url.pathname);
        if (m && SESSION_NAME_RE.test(m[1])) {
            const name = m[1];
            if (req.method === 'GET' && m[2]) return json(res, 200, { ip: await containerIp(docker, name, o.network, run) });
            if (req.method === 'DELETE' && !m[2]) {
                // only a container that is one of ours: the session label and exactly this name
                await removeSession(name);
                return json(res, 204);
            }
        }
        if (m) return json(res, 400, { error: 'name' });
        return json(res, 404, { error: 'not_found' });
    }

    const server = http.createServer((req, res) => {
        handle(req, res).catch((e) => {
            log('launcher_error', { reason: safeErrorNote(e) });
            if (!res.headersSent) json(res, 500, { error: 'launcher' });
            else res.destroy();
        });
    });
    await new Promise((r) => server.listen(o.port ?? 0, o.host ?? '127.0.0.1', r));
    const port = server.address().port;
    log('listening', { step: String(port) });
    return {
        port,
        url: `http://${o.host ?? '127.0.0.1'}:${port}`,
        close: () => new Promise((r) => server.close(r)),
    };
}
