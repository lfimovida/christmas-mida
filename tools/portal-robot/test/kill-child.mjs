// Test fixture (MED-3): a stand-in for the stream service that starts one
// session browser, prints its pids and profile, and waits to be SIGKILLed.
import { startEgressProxy } from '../lib/stream/egress.mjs';
import { LocalChromeLauncher } from '../lib/stream/launcher.mjs';

const egress = await startEgressProxy({ allow: [] });
const h = await new LocalChromeLauncher({ proxyUrl: egress.url }).launch('kill-test');
process.stdout.write(JSON.stringify({ pid: h.pid, chromePid: h.chromePid, profileDir: h.profileDir }) + '\n');
setInterval(() => {}, 60_000);
