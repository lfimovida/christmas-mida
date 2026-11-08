// Child process for crash-resistance tests: runs a real worker, creates a synthetic meeting and reports
// {port, avatarUrl} on stdout. Dummy secrets only (set by the harness); no network.
import * as h from './harness.mjs';

const w = await h.startWorker();
const platform = await h.fakePlatform();
const uuid = h.uuidFor(661);
const created = await w.api('POST', '/api/meetings', h.createBody(uuid, platform));
console.log(JSON.stringify({ port: w.port, avatarUrl: created.json?.avatar_url ?? null, status: created.status, generation: h.generationForUuid(uuid), webhookSecret: h.WEBHOOK_SECRET }));
setInterval(() => {}, 1 << 30);
