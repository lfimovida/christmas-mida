import { test } from 'node:test';
import assert from 'node:assert/strict';
import { request } from '../lib/http.js';
import * as h from '../test-support/harness.mjs';

test('provider deadlines bound headers and stalled bodies even when AbortSignal is ignored', async () => {
    const pending = () => new Promise(() => {});
    await assert.rejects(request(pending, 'https://synthetic.test', {}, { timeoutMs: 20 }), /deadline/);
    const stalled = async () => new Response(new ReadableStream({ pull: pending }));
    await assert.rejects(request(stalled, 'https://synthetic.test', {}, { timeoutMs: 20 }), /deadline/);
});

test('provider responses reject redirects and oversized bodies', async () => {
    await assert.rejects(request(async () => new Response(null, { status: 302 }), 'https://synthetic.test'), /redirect/);
    await assert.rejects(request(async () => new Response('too large'), 'https://synthetic.test', {}, { maxBytes: 3 }), /exceeds/);
});

test('callback deadlines bound providers that ignore AbortSignal without exposing their errors', async () => {
    const ob = new h.lib.outbox.Outbox({ sid: 'deadlinetest', uuid: 'synthetic', url: 'https://synthetic.test', token: 'synthetic', cfg: { ...h.lib.config.config.callbacks, timeoutMs: 20 }, fetchImpl: () => new Promise(() => {}) });
    try {
        const result = await ob.post({ id: 1, type: 'state', body: {} });
        assert.equal(result.kind, 'retry');
        ob.fetch = async () => { throw new Error('https://synthetic.test/?token=sensitive'); };
        assert.doesNotMatch((await ob.post({ id: 2, type: 'state', body: {} })).why, /sensitive|token=/);
    } finally { ob.dispose(); }
});
