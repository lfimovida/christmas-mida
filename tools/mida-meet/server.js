// mida-meet worker (LF-100512): the real-time half of «Mida nas reuniões». The platform (lf-seguros-web)
// creates and drives meetings through /api/* and receives events/state/minutes callbacks; this process
// owns only what needs a long-lived process: Recall's audio websocket, Azure STT, wake word, TTS and the
// avatar page. Routes are in lib/app.js; every setting is an env variable (README.md).
import { config, assertConfig } from './lib/config.js';
import * as store from './lib/store.js';
import { createWorker } from './lib/app.js';
import { kbSize, reloadKb } from './lib/kb.js';
import { defaultDeps } from './lib/meeting.js';
import { platformAuthority, platformAuthorityConfigured } from './lib/platform-authority.js';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

export async function startWorker(deps) {
assertConfig();
// Capture authority (André 29/10): the platform's organiser declaration, asked per meeting
// (lib/platform-authority.js). An injected authority (local pilot, tests) is never replaced.
if (!deps?.verifyCaptureAuthority && platformAuthorityConfigured()) deps = platformAuthority(deps || defaultDeps());
const worker = createWorker(deps ? { deps } : {});
deps?.attachWorker?.(worker);

// IMAP auto-join (prototype feature), off unless MIDA_MEET_INVITES=1. In P3 invites create the meeting
// through the platform API instead of launching a bot here.
if (config.invites) {
    const { InvitePoller } = await import('./lib/invites.js');
    const invites = new InvitePoller({ launch: worker.launchMeeting, cancel: worker.cancelMeeting, settings: store.loadSettings });
    worker.invites = invites;
    if (invites.enabled()) {
        setTimeout(() => invites.tick().catch((e) => console.error('invites', e.message)), 5000);
        setInterval(() => invites.tick().catch((e) => console.error('invites', e.message)), 60000);
    }
}

const port = await worker.listen(config.port, process.env.MIDA_MEET_LISTEN_HOST);
console.log(`mida-meet worker listening on ${port}; ${worker.meetings.size} meetings; kb ${kbSize()} chunks; legacy admin ${config.legacyAdmin ? 'on' : 'off'}; invites ${config.invites ? 'on' : 'off'}`);

// Knowledge base: copy a new DATA_DIR/kb.json in place, then `kill -HUP <pid>` (or POST /api/kb/reload).
process.on('SIGHUP', () => {
    try { console.log(`SIGHUP: knowledge base reloaded, ${reloadKb()} chunks`); } catch (e) { console.error('SIGHUP: kb reload failed: ' + e.message); }
});

for (const sig of ['SIGTERM', 'SIGINT']) {
    process.on(sig, () => {
        console.log(`${sig}: closing (state and outboxes stay on disk)`);
        worker.close().finally(() => process.exit(0));
        setTimeout(() => process.exit(0), 5000).unref();
    });
}
return worker;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) await startWorker();
