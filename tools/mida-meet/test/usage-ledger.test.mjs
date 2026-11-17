import test from 'node:test';
import assert from 'node:assert/strict';
import { normalizeUsage, addOperation, ledgerSnapshot } from '../lib/usage.js';

test('usage ledger keeps measured dimensions and a generation session', () => {
    const u = normalizeUsage({ variant: 'web_gpu' }, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    addOperation(u, 'answer', { input_tokens: 4, output_tokens: 6, total_tokens: 10, provider: 'azure_openai', deployment: 'd' });
    assert.equal(Object.values(u.operations).find((x) => x.operation === 'answer').total_tokens, 10);
    const l = ledgerSnapshot(u, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    assert.equal(l.schema_version, 1);
    assert.equal(l.session, l.generation);
});

test('duplicate provider request key is not counted twice', () => {
    const u = normalizeUsage({}, 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    assert.equal(addOperation(u, 'minutes', { total_tokens: 10, idempotencyKey: 'r1' }), true);
    assert.equal(addOperation(u, 'minutes', { total_tokens: 10, idempotencyKey: 'r1' }), false);
    assert.equal(u.operations.minutes.total_tokens, 10);
});
