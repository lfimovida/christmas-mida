import test from 'node:test';
import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';

test('dev-fake printed create/action examples share a generation and run against local fakes', async () => {
    const child = spawn(process.execPath, [fileURLToPath(new URL('../scripts/dev-fake.mjs', import.meta.url))], {
        env: { ...process.env, PORT: '0', MIDA_MEET_INVITES: '0' }, stdio: ['ignore', 'pipe', 'pipe'],
    });
    let output = '';
    try {
        await new Promise((resolve, reject) => {
            const timer = setTimeout(() => reject(new Error('fake startup timed out')), 15000);
            child.once('exit', () => { clearTimeout(timer); reject(new Error('fake exited before examples')); });
            child.stdout.on('data', (chunk) => {
                output += chunk;
                if (output.match(/-d '\{[^\n]+\}'/g)?.length === 2) { clearTimeout(timer); resolve(); }
            });
            child.stderr.on('data', () => {});
        });
        const base = /worker\s+(http:\/\/127\.0\.0\.1:\d+)/.exec(output)[1];
        const token = /\(bearer ([^)]+)\)/.exec(output)[1];
        const examples = [...output.matchAll(/-d '(\{[^\n]+\})'/g)].map((match) => JSON.parse(match[1]));
        assert.equal(examples[0].generation, examples[1].generation);
        const headers = { authorization: `Bearer ${token}`, 'content-type': 'application/json' };
        const created = await fetch(`${base}/api/meetings`, { method: 'POST', headers, body: JSON.stringify(examples[0]), signal: AbortSignal.timeout(5000) });
        assert.equal(created.status, 201);
        const action = await fetch(`${base}/api/meetings/${examples[0].uuid}/actions`, { method: 'POST', headers,
            body: JSON.stringify({ generation: examples[1].generation, action: 'mute' }), signal: AbortSignal.timeout(5000) });
        assert.equal(action.status, 200);
    } finally {
        child.kill();
        await new Promise((resolve) => { if (child.exitCode !== null) resolve(); else child.once('exit', resolve); });
    }
});
