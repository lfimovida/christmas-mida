import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import * as h from '../test-support/harness.mjs';
import * as recall from '../lib/recall.js';
import { chat } from '../lib/azure.js';

test('Recall and Azure failures keep status but discard reflected secrets and provider response bodies', async () => {
    const secret = 'synthetic-reflected-secret-not-real';
    const server = http.createServer((_req, response) => response.writeHead(401, { 'content-type': 'application/json' }).end(JSON.stringify({ detail: secret })));
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const config = h.lib.config.config;
    const previous = { base: config.recall.base, endpoint: config.azure.endpoint };
    const endpoint = `http://127.0.0.1:${server.address().port}`;
    config.recall.base = endpoint; config.azure.endpoint = endpoint;
    try {
        await assert.rejects(recall.getBot('fixture'), error => {
            assert.equal(error.status, 401);
            assert.equal(error.message, 'Recall GET /bot/fixture/ -> 401');
            assert.equal(error.body, undefined);
            assert.ok(!JSON.stringify(error).includes(secret));
            return true;
        });
        await assert.rejects(chat([]), { message: 'Azure chat 401' });
    } finally {
        config.recall.base = previous.base; config.azure.endpoint = previous.endpoint;
        await new Promise(resolve => server.close(resolve));
    }
});
