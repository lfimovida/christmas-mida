// Component-level unit test for LF-100102: the permanent validation counter must
// NOT show green when documents were rejected (rejected is counted separately
// from pending, so 0 pending is not "all validated"). Run:
// `node tests/js/docValidation.test.mjs`.
import assert from 'node:assert';
import { validationCounterState } from '../../resources/js/lib/docValidation.js';

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }

test('nothing submitted → no counter', () => {
    assert.strictEqual(validationCounterState(null), null);
    assert.strictEqual(validationCounterState({ total: 0, pending: 0, rejected: 0 }), null);
});

test('pending documents → blue "por validar" with the count', () => {
    const s = validationCounterState({ total: 3, pending: 2, approved: 1, rejected: 0 });
    assert.deepStrictEqual(s, { tone: 'pending', count: 2 });
});

test('0 pending but some REJECTED → amber, never green (the HIGH-1 regression)', () => {
    const s = validationCounterState({ total: 2, pending: 0, approved: 0, rejected: 2 });
    assert.deepStrictEqual(s, { tone: 'rejected', count: 2 });
});

test('everything validated → green', () => {
    const s = validationCounterState({ total: 2, pending: 0, approved: 2, rejected: 0 });
    assert.strictEqual(s.tone, 'validated');
});

test('pending wins over rejected when both present', () => {
    const s = validationCounterState({ total: 3, pending: 1, approved: 0, rejected: 2 });
    assert.strictEqual(s.tone, 'pending');
});

console.log(`\n${passed} passing`);
