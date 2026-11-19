// LF-100390 — Mida phone calls worker (prototype, internal test phones only). See README.md.
import WebSocket from 'ws';
import { loadConfig } from './lib/config.js';
import { createAcsClient } from './lib/acs.js';
import { createPlatformClient } from './lib/platform.js';
import { CallGuard } from './lib/guard.js';
import { createApp } from './lib/app.js';

let cfg;
try {
    cfg = loadConfig();
} catch (e) {
    console.error(e.message);
    process.exit(2);
}

const speech = cfg.engine === 'cascade'
    ? (await import('./lib/speech.js')).createAzureSpeech({ ...cfg.speech, sampleRate: cfg.sampleRate })
    : null;

const app = createApp({
    cfg,
    acs: createAcsClient(cfg.acs),
    platform: createPlatformClient(cfg.platform),
    speech,
    guard: new CallGuard({ ...cfg, dataDir: cfg.dataDir }),
    openSocket: (url, headers) => new WebSocket(url, { headers }),
});

app.server.listen(cfg.port, () => {
    console.log(`[mida-calls] listening on :${cfg.port}, engine ${cfg.engine}, ${cfg.allowlist.length} allowed phone(s), ${cfg.dailyMinutes} min/day`);
});

// Docker sends SIGTERM on redeploy (Node is PID 1, so no default handler): hang up live calls and
// record their minutes before exiting, or the ACS leg stays open and keeps billing.
const stop = async (sig) => {
    console.log(`[mida-calls] ${sig}: stopping, ${[...app.calls.values()].filter((c) => !c.ended).length} live call(s)`);
    setTimeout(() => process.exit(1), 8000).unref();
    await app.shutdown();
    process.exit(0);
};
process.once('SIGTERM', stop);
process.once('SIGINT', stop);
