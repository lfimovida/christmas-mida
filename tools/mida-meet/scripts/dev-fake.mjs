// Run the worker locally with a FAKE Recall and FAKE Azure (no keys, no network calls to either) plus a
// fake platform that prints every callback. Bots walk ready → joining_call → in_call_recording on their
// own (every 5 s); POST /fake/end/<bot_id> on PORT+1 ends a call (→ done → minutes).
// Usage: node scripts/dev-fake.mjs   (worker on PORT or 3000; the token printed below is a dev value)
import http from 'node:http';
const h = await import('../test-support/harness.mjs');

const recall = h.fakeRecall();
const platform = await h.fakePlatform();
// The platform chooses the durable generation before creation; reuse it on all actions.
const demoUuid = h.uuidFor(1);
const demoGeneration = h.generationForUuid(demoUuid);
const w = { worker: h.lib.app.createWorker({ deps: h.fakeDeps({ recall }) }) };
const port = await w.worker.listen(Number(process.env.PORT || 3000));

const seen = new Set();
setInterval(async () => {
    for (const [id, bot] of recall.bots) {
        const code = bot.status_changes.at(-1).code;
        const next = { ready: 'joining_call', joining_call: 'in_call_recording' }[code];
        if (next) recall.setStatus(id, next);
    }
    await w.worker.pollAll();
    for (const r of platform.received) {
        if (seen.has(r)) continue;
        seen.add(r);
        console.log(`[platform] ${r.path}\n${JSON.stringify(r.body, null, 1).slice(0, 1500)}`);
    }
}, 5000);

http.createServer((req, res) => {
    const m = /^\/fake\/end\/(.+)$/.exec(req.url);
    if (req.method === 'POST' && m && recall.bots.has(m[1])) {
        recall.setStatus(m[1], 'call_ended');
        recall.setStatus(m[1], 'done');
        recall.bots.get(m[1]).status_changes.at(-1).created_at = new Date(Date.now() - 3600_000).toISOString();
        return res.end('ended\n');
    }
    res.writeHead(404).end();
}).listen(port + 1, '127.0.0.1');

console.log(`worker      http://127.0.0.1:${port}  (bearer ${h.WORKER_TOKEN})
fake ctl    http://127.0.0.1:${port + 1}/fake/end/<bot_id>
callbacks   ${platform.base}/api/mida-meet/meetings/<uuid>/{events,state,minutes}

curl -s -XPOST 127.0.0.1:${port}/api/meetings -H 'authorization: Bearer ${h.WORKER_TOKEN}' -H 'content-type: application/json' \\
  -d '{"uuid":"${demoUuid}","generation":"${demoGeneration}","title":"Teste","platform":"zoom","join_url":"https://zoom.us/j/1","variant":"web_4_core","language":"pt-PT","callback_url":"${platform.callbackUrl(demoUuid)}?generation=${demoGeneration}","callback_token":"dev"}'
curl -s -XPOST 127.0.0.1:${port}/api/meetings/${h.uuidFor(1)}/actions -H 'authorization: Bearer ${h.WORKER_TOKEN}' -H 'content-type: application/json' \\
  -d '{"generation":"${demoGeneration}","action":"simulate","text":"Mida, qual é a carência para partos?"}'`);
