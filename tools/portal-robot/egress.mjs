#!/usr/bin/env node
// LF-100608 — the egress proxy of the stream service as its own process (the
// docker launcher's session containers sit on an internal network whose only
// way out is this proxy). Same allowlist and checks as the local launcher's
// in-process proxy: lib/stream/egress.mjs.
//
// Environment:
//   PORTAL_STREAM_ALLOWED_HOSTS  allowlist override (comma-separated); default: the AT / SS portals
//   PORTAL_EGRESS_HOST           default 0.0.0.0 (it serves the session network)
//   PORTAL_EGRESS_PORT           default 3128
import { DEFAULT_ALLOWED_HOSTS, parseAllowList, startEgressProxy } from './lib/stream/egress.mjs';
import { makeLogger } from './lib/safe.mjs';

const env = process.env;
const log = makeLogger();
const allow = env.PORTAL_STREAM_ALLOWED_HOSTS ? parseAllowList(env.PORTAL_STREAM_ALLOWED_HOSTS) : [...DEFAULT_ALLOWED_HOSTS];

const proxy = await startEgressProxy({
    allow,
    host: env.PORTAL_EGRESS_HOST || '0.0.0.0',
    port: Number(env.PORTAL_EGRESS_PORT || 3128),
    log,
});
log('egress_listening', { step: proxy.url });

const shutdown = async () => {
    await proxy.close();
    process.exit(0);
};
process.on('SIGTERM', shutdown);
process.on('SIGINT', shutdown);
