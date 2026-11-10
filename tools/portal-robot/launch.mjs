#!/usr/bin/env node
// LF-100699 — the portal launcher (lib/stream/launcher-service.mjs): the only
// container with the Docker socket. Internal only: never give it a public route.
//
// Environment:
//   PORTAL_STREAM_SECRET       the shared secret (the launcher key is derived from it), ≥ 32 chars
//   PORTAL_STREAM_IMAGE        the session browser image
//   PORTAL_STREAM_NETWORK      the internal session network
//   PORTAL_STREAM_EGRESS_URL   the egress proxy the session containers use
//   PORTAL_STREAM_MEMORY       per session container (default 768m)
//   PORTAL_STREAM_MAX_SECONDS  hard lifetime of a session container (default 1200)
//   PORTAL_STREAM_MAX_SESSIONS most session containers alive at once (default 3; same value as portal-stream)
//   PORTAL_LAUNCHER_PORT       default 8791; PORTAL_LAUNCHER_HOST default 0.0.0.0
import { startLauncherService } from './lib/stream/launcher-service.mjs';
import { launcherKey } from './lib/stream/sign.mjs';
import { makeLogger } from './lib/safe.mjs';

const env = process.env;
const log = makeLogger();
const secret = env.PORTAL_STREAM_SECRET || '';
if (secret.length < 32) {
    process.stderr.write('PORTAL_STREAM_SECRET missing or shorter than 32 characters\n');
    process.exit(64);
}
for (const name of ['PORTAL_STREAM_IMAGE', 'PORTAL_STREAM_NETWORK', 'PORTAL_STREAM_EGRESS_URL']) {
    if (!env[name]) {
        process.stderr.write(`${name} missing\n`);
        process.exit(64);
    }
}

const service = await startLauncherService({
    key: launcherKey(secret),
    image: env.PORTAL_STREAM_IMAGE,
    network: env.PORTAL_STREAM_NETWORK,
    proxyUrl: env.PORTAL_STREAM_EGRESS_URL,
    memory: env.PORTAL_STREAM_MEMORY || '768m',
    maxSeconds: Number(env.PORTAL_STREAM_MAX_SECONDS || 1200),
    maxSessions: Number(env.PORTAL_STREAM_MAX_SESSIONS || 3),
    port: Number(env.PORTAL_LAUNCHER_PORT || 8791),
    host: env.PORTAL_LAUNCHER_HOST || '0.0.0.0',
    log,
});

const shutdown = async () => {
    await service.close();
    process.exit(0);
};
process.on('SIGTERM', shutdown);
process.on('SIGINT', shutdown);
