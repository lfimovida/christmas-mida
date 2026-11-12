#!/usr/bin/env node
// LF-1560 (fatia 2) — the stream service (streamed portal login + robot).
//
// Environment:
//   PORTAL_STREAM_SECRET         shared with Laravel (PORTAL_ROBOT_STREAM_SECRET), ≥ 32 chars
//   PORTAL_STREAM_CALLBACK_URL   Laravel's base URL as seen from here (e.g. http://lf-app)
//   PORTAL_STREAM_ALLOWED_ORIGIN the app's public URL (WebSocket Origin check), comma-separated
//   PORTAL_STREAM_PORT           default 8790; PORTAL_STREAM_HOST default 127.0.0.1
//   PORTAL_STREAM_MAX_SESSIONS   default 3
//   PORTAL_STREAM_LAUNCHER       local (default) | docker | remote (LF-100699: no Docker socket here,
//                                the internal launcher at PORTAL_LAUNCHER_URL starts the session containers)
//   PORTAL_STREAM_ALLOWED_HOSTS  egress allowlist override (comma-separated, see lib/stream/egress.mjs)
//   PORTAL_STREAM_EGRESS_URL     docker launcher: the egress proxy the session containers use
//   PORTAL_STREAM_IMAGE, PORTAL_STREAM_NETWORK, PORTAL_STREAM_MEMORY  docker launcher
//   PORTAL_STREAM_MAX_SECONDS    docker launcher: hard lifetime of a session container (default 1200: gone by the platform's 20-minute ceiling, LF-1628)
//   PORTAL_STREAM_INSTANCE       docker launcher: instance label (default: hostname; must differ between
//                                the old and the new container of a rolling deploy)
//   PORTAL_ROBOT_VERSION         the image tag this robot runs, reported by /healthz (LF-100614)
//   CHROME_BIN                   local launcher
//
// Do not point this at the real portals from a machine where the AT/SS
// validation (LF-1372) has not been signed off.
import { DEFAULT_ALLOWED_HOSTS, parseAllowList, startEgressProxy } from './lib/stream/egress.mjs';
import { DockerLauncher, LocalChromeLauncher, RemoteDockerLauncher, reapOrphanContainers, reapOrphans } from './lib/stream/launcher.mjs';
import { startStreamServer } from './lib/stream/server.mjs';
import { launcherKey } from './lib/stream/sign.mjs';
import { makeLogger, safeErrorNote } from './lib/safe.mjs';

const env = process.env;
const log = makeLogger();
const secret = env.PORTAL_STREAM_SECRET || '';
if (secret.length < 32) {
    process.stderr.write('PORTAL_STREAM_SECRET missing or shorter than 32 characters\n');
    process.exit(64);
}
if (!env.PORTAL_STREAM_CALLBACK_URL) {
    process.stderr.write('PORTAL_STREAM_CALLBACK_URL missing\n');
    process.exit(64);
}
// the WebSocket only accepts the app's own pages (with the ticket on top)
if (!env.PORTAL_STREAM_ALLOWED_ORIGIN) {
    process.stderr.write('PORTAL_STREAM_ALLOWED_ORIGIN missing (the app URL, e.g. https://lfimovida.pt)\n');
    process.exit(64);
}

const allow = env.PORTAL_STREAM_ALLOWED_HOSTS ? parseAllowList(env.PORTAL_STREAM_ALLOWED_HOSTS) : [...DEFAULT_ALLOWED_HOSTS];
let egress = null;
let launcher;
// MED-3: whatever a previous run of this service left behind goes first
const reaped = reapOrphans();
log('startup_reap', { count: reaped.killed + reaped.removed });
const maxSeconds = Number(env.PORTAL_STREAM_MAX_SECONDS || 1200);
const launcherMode = env.PORTAL_STREAM_LAUNCHER || 'local';
if (launcherMode === 'remote') {
    // LF-100699: no Docker socket here; the internal launcher service starts and removes the session containers
    if (!env.PORTAL_LAUNCHER_URL) {
        process.stderr.write('PORTAL_LAUNCHER_URL missing (the internal launcher, e.g. http://portal-launcher:8791)\n');
        process.exit(64);
    }
    launcher = new RemoteDockerLauncher({ url: env.PORTAL_LAUNCHER_URL, key: launcherKey(secret) });
    // In the background: the service must answer (healthz, Laravel) even while the
    // launcher is still starting or slow. Retried until the launcher takes it, so
    // this instance's leftovers never wait for their hard lifetime.
    (async () => {
        for (let i = 1; ; i++) {
            try {
                log('startup_reap', { count: await launcher.reap() });
                return;
            } catch (e) {
                if (i === 1 || i % 10 === 0) log('startup_reap_failed', { reason: safeErrorNote(e), count: i });
                await new Promise((r) => setTimeout(r, Math.min(30_000, 3_000 * i)));
            }
        }
    })();
} else if (launcherMode === 'docker') {
    // only this instance's leftovers and containers past their lifetime: a rolling deploy keeps the old instance's live sessions
    log('startup_reap', { count: await reapOrphanContainers({ maxSeconds }) });
    launcher = new DockerLauncher({
        image: env.PORTAL_STREAM_IMAGE,
        network: env.PORTAL_STREAM_NETWORK,
        proxyUrl: env.PORTAL_STREAM_EGRESS_URL,
        memory: env.PORTAL_STREAM_MEMORY || '768m',
        // hard lifetime of a session container (the session itself ends far sooner)
        maxSeconds,
    });
} else {
    egress = await startEgressProxy({ allow, log });
    launcher = new LocalChromeLauncher({ proxyUrl: egress.url });
}

const server = await startStreamServer({
    secret,
    callbackBase: env.PORTAL_STREAM_CALLBACK_URL,
    allowedOrigins: parseAllowList(env.PORTAL_STREAM_ALLOWED_ORIGIN || ''),
    launcher,
    maxSessions: Number(env.PORTAL_STREAM_MAX_SESSIONS || 3),
    port: Number(env.PORTAL_STREAM_PORT || 8790),
    host: env.PORTAL_STREAM_HOST || '127.0.0.1',
    // LF-100614: the image tag (IMAGE_TAG on Coolify), reported by /healthz
    version: (env.PORTAL_ROBOT_VERSION || '').replace(/[^a-zA-Z0-9_.-]/g, '').slice(0, 80) || undefined,
    log,
});

const shutdown = async () => {
    await server.close();
    await egress?.close();
    process.exit(0);
};
process.on('SIGTERM', shutdown);
process.on('SIGINT', shutdown);
