// Child process for crash-resistance tests: runs a real worker, creates two synthetic meetings and reports
// {port, avatarUrl, meetings, callbackBase} on stdout. Dummy secrets only (set by the harness); no network.
import * as h from './harness.mjs';

const w = await h.startWorker();
const platform = await h.fakePlatform();
const meetings = [];
for (const n of [661, 662]) {
    const uuid = h.uuidFor(n);
    const created = await w.api('POST', '/api/meetings', h.createBody(uuid, platform));
    meetings.push({ uuid, sid: w.worker.byUuid(uuid)?.sid ?? null, generation: h.generationForUuid(uuid), botId: created.json?.bot_id ?? null, avatarUrl: created.json?.avatar_url ?? null, status: created.status });
}
const [first] = meetings;
console.log(JSON.stringify({ port: w.port, avatarUrl: first.avatarUrl, status: first.status, generation: first.generation, webhookSecret: h.WEBHOOK_SECRET, meetings, callbackBase: platform.base, dataDir: h.dataDirPath }));
setInterval(() => {}, 1 << 30);
