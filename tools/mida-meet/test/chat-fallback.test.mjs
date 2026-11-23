// LF-101133: answers and minutes go to a second provider only after an Azure provider failure.
import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { spawnSync } from 'node:child_process';
import * as h from '../test-support/harness.mjs';
import { chat } from '../lib/azure.js';

const config = h.lib.config.config;

function server(handler) {
    const calls = [];
    const s = http.createServer((req, res) => {
        let body = '';
        req.on('data', (c) => { body += c; });
        req.on('end', () => { calls.push({ url: req.url, headers: req.headers, body: body ? JSON.parse(body) : null }); handler(req, res, calls.length); });
    });
    return new Promise((resolve) => s.listen(0, '127.0.0.1', () => resolve({ calls, url: `http://127.0.0.1:${s.address().port}`, close: () => new Promise((r) => { s.closeAllConnections?.(); s.close(r); }) })));
}

const answer = (content, model = 'm') => JSON.stringify({ model, choices: [{ message: { content } }], usage: { prompt_tokens: 3, completion_tokens: 2, total_tokens: 5 } });
const status = (code, body = '{}') => (_req, res) => res.writeHead(code, { 'content-type': 'application/json' }).end(body);

async function withProviders(azureHandler, fallbackHandler, { fallback = true, azureTimeoutMs = 30000 } = {}, fn) {
    const azure = await server(azureHandler);
    const second = await server(fallbackHandler);
    const saved = { azure: { ...config.azure }, chatFallback: { ...config.chatFallback } };
    Object.assign(config.azure, { endpoint: azure.url, key: 'azure-test-key', deployment: 'gpt-test', chatTimeoutMs: azureTimeoutMs });
    Object.assign(config.chatFallback, fallback
        ? { baseUrl: second.url, key: 'fallback-test-key', model: 'mistral-medium-latest', provider: 'mistral', timeoutMs: 5000 }
        : { baseUrl: '', key: '', model: '' });
    try { await fn({ azure, second }); } finally {
        Object.assign(config.azure, saved.azure); Object.assign(config.chatFallback, saved.chatFallback);
        await azure.close(); await second.close();
    }
}

const messages = [{ role: 'user', content: 'Olá' }];

test('without MIDA_CHAT_FALLBACK_* an Azure failure is thrown as before and nothing else is called', async () => {
    await withProviders(status(503), status(200, answer('nunca')), { fallback: false }, async ({ second }) => {
        await assert.rejects(chat(messages), { message: 'Azure chat 503' });
        assert.equal(second.calls.length, 0);
    });
});

test('MIDA_AZURE_CHAT_TIMEOUT_MS sets the Azure chat timeout; empty or 0 keeps 30000', () => {
    const read = (value) => {
        const env = { ...process.env };
        delete env.MIDA_AZURE_CHAT_TIMEOUT_MS;
        if (value !== undefined) env.MIDA_AZURE_CHAT_TIMEOUT_MS = value;
        const out = spawnSync(process.execPath, ['--input-type=module', '-e',
            `const { config } = await import(${JSON.stringify(new URL('../lib/config.js', import.meta.url).href)}); process.stdout.write(String(config.azure.chatTimeoutMs));`],
        { env, encoding: 'utf8' });
        assert.equal(out.status, 0, out.stderr);
        return Number(out.stdout);
    };
    assert.equal(read('1234'), 1234);
    assert.equal(read(undefined), 30000);
    assert.equal(read('0'), 30000);
});

test('the default config has the fallback off', () => {
    assert.equal(config.chatFallback.baseUrl, '');
    assert.equal(config.chatFallback.model, '');
    assert.equal(config.azure.chatTimeoutMs, 30000);
});

test('Azure answers: the second provider is never called', async () => {
    await withProviders(status(200, answer('Olá do Azure')), status(200, answer('nunca')), {}, async ({ second }) => {
        assert.equal(await chat(messages), 'Olá do Azure');
        assert.equal(second.calls.length, 0);
    });
});

for (const code of [503, 500, 429, 408, 401, 403]) {
    test(`Azure ${code}: the second provider answers, with its model, its key and its usage`, async () => {
        await withProviders(status(code), status(200, answer('Olá da Mistral', 'mistral-medium-2604')), {}, async ({ azure, second }) => {
            const usage = [];
            assert.equal(await chat(messages, { operation: 'answer', onUsage: (t, d) => usage.push([t, d]) }), 'Olá da Mistral');
            assert.equal(azure.calls.length, 1);
            assert.equal(second.calls.length, 1);
            assert.equal(second.calls[0].url, '/chat/completions');
            assert.equal(second.calls[0].headers.authorization, 'Bearer fallback-test-key');
            assert.equal(second.calls[0].headers['api-key'], undefined);
            assert.equal(second.calls[0].body.model, 'mistral-medium-latest');
            assert.deepEqual(second.calls[0].body.messages, messages);
            assert.equal(usage.length, 1);
            assert.equal(usage[0][1].provider, 'mistral');
            assert.equal(usage[0][1].model, 'mistral-medium-2604');
        });
    });
}

test('Azure times out: the second provider answers', async () => {
    const hang = () => {};
    await withProviders(hang, status(200, answer('a tempo')), { azureTimeoutMs: 200 }, async ({ second }) => {
        assert.equal(await chat(messages), 'a tempo');
        assert.equal(second.calls.length, 1);
    });
});

test('Azure unreachable (connection refused): the second provider answers', async () => {
    await withProviders(status(200), status(200, answer('sem Azure')), {}, async ({ azure, second }) => {
        await azure.close();
        assert.equal(await chat(messages), 'sem Azure');
        assert.equal(second.calls.length, 1);
    });
});

for (const code of [400, 404]) {
    test(`Azure ${code} is not a provider failure: no fallback`, async () => {
        await withProviders(status(code), status(200, answer('nunca')), {}, async ({ second }) => {
            await assert.rejects(chat(messages), { message: `Azure chat ${code}` });
            assert.equal(second.calls.length, 0);
        });
    });
}

test('an unreadable Azure JSON answer is not retried elsewhere', async () => {
    await withProviders(status(200, answer('não é json')), status(200, answer('{"ok":true}')), {}, async ({ second }) => {
        await assert.rejects(chat(messages, { json: true }), SyntaxError);
        assert.equal(second.calls.length, 0);
    });
});

test('minutes (json mode) keep response_format and parse on the second provider', async () => {
    await withProviders(status(502), status(200, answer('{"decisoes":["x"]}')), {}, async ({ second }) => {
        assert.deepEqual(await chat(messages, { json: true, maxTokens: 4000, temperature: 0 }), { decisoes: ['x'] });
        assert.deepEqual(second.calls[0].body.response_format, { type: 'json_object' });
        assert.equal(second.calls[0].body.max_tokens, 4000);
        assert.equal(second.calls[0].body.temperature, 0);
    });
});

test('both providers fail: the second failure is thrown, without provider bodies', async () => {
    await withProviders(status(503), status(500, JSON.stringify({ detail: 'synthetic-secret' })), {}, async () => {
        await assert.rejects(chat(messages), (error) => {
            assert.equal(error.message, 'Fallback chat 500');
            assert.equal(error.status, 500);
            assert.ok(!JSON.stringify(error).includes('synthetic-secret'));
            return true;
        });
    });
});

test('a half-configured fallback (no model) stays off', async () => {
    await withProviders(status(503), status(200, answer('nunca')), {}, async ({ second }) => {
        config.chatFallback.model = '';
        await assert.rejects(chat(messages), { message: 'Azure chat 503' });
        assert.equal(second.calls.length, 0);
    });
});

// The real egress policy (not the loopback shortcut the tests above use): without this the
// fallback is refused in production with «destination not allowed».
test('egress: the fallback origin is allowed only when the fallback is fully configured, and nothing else', async () => {
    const { destinationAllowed } = await import('../lib/http.js');
    const saved = { ...config.chatFallback }; const allowHttp = config.allowHttp;
    try {
        config.allowHttp = false;
        Object.assign(config.chatFallback, { baseUrl: 'https://api.mistral.ai/v1', key: 'k', model: 'mistral-medium-latest' });
        assert.equal(destinationAllowed('https://api.mistral.ai/v1/chat/completions'), true);
        for (const other of ['https://api.mistral.ai.evil.test/v1/chat/completions', 'https://evil.api.mistral.ai/v1/chat/completions',
            'http://api.mistral.ai/v1/chat/completions', 'https://api.mistral.ai:8443/v1/chat/completions', 'https://user:p@api.mistral.ai/v1']) {
            assert.equal(destinationAllowed(other), false, other);
        }
        config.chatFallback.model = '';
        assert.equal(destinationAllowed('https://api.mistral.ai/v1/chat/completions'), false);
        Object.assign(config.chatFallback, { baseUrl: '', key: '', model: '' });
        assert.equal(destinationAllowed('https://api.mistral.ai/v1/chat/completions'), false);
    } finally { Object.assign(config.chatFallback, saved); config.allowHttp = allowHttp; }
});

test('an Azure URL our own egress policy refuses is a configuration error: no fallback', async () => {
    const saved = { azure: { ...config.azure }, chatFallback: { ...config.chatFallback } }; const allowHttp = config.allowHttp;
    const warn = console.warn; const warned = [];
    try {
        console.warn = (line) => warned.push(String(line));
        config.allowHttp = false;
        Object.assign(config.azure, { endpoint: 'http://127.0.0.1:9', key: 'k', deployment: 'd' }); // plain http with MIDA_MEET_ALLOW_HTTP off
        Object.assign(config.chatFallback, { baseUrl: 'https://fallback.synthetic.test/v1', key: 'k', model: 'm' });
        await assert.rejects(chat(messages), { message: 'destination not allowed' });
        assert.deepEqual(warned.filter((l) => l.includes('falling back')), []);
    } finally { console.warn = warn; Object.assign(config.azure, saved.azure); Object.assign(config.chatFallback, saved.chatFallback); config.allowHttp = allowHttp; }
});
