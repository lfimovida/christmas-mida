// Child process for synthetic crash/restart tests; every provider comes from the harness.
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import * as h from './harness.mjs';

const dataDir = fs.realpathSync(process.env.MIDA_TEST_DATA_DIR);
if (path.dirname(dataDir) !== fs.realpathSync(os.tmpdir()) || !path.basename(dataDir).startsWith('mida-meet-test-')) {
    throw new Error('Synthetic restart test directory required');
}
h.lib.config.config.dataDir = dataDir;
const recall = h.fakeRecall();
for (const meta of h.lib.store.loadAllMetas()) {
    if (meta.botId) recall.bots.set(meta.botId, { id: meta.botId, metadata: { app: 'mida-meet', sid: meta.sid, generation: meta.generation }, status_changes: [{ code: meta.status, created_at: meta.statusAt || new Date().toISOString() }], recordings: [] });
}
const w = await h.startWorker(h.fakeDeps({ recall }));
process.send({ base: w.base, wsBase: w.wsBase });
process.on('message', async (message) => {
    if (message === 'close') { await w.worker.close(); process.disconnect(); }
    if (message === 'poll') { await w.worker.pollAll(); process.send({ polled: true }); }
});
