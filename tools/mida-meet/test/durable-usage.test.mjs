import { test } from 'node:test';
import assert from 'node:assert/strict';
import { UsageLedger } from '../lib/usage.js';
import * as h from '../test-support/harness.mjs';

const details = { provider: 'azure_openai', service: 'chat', model: 'synthetic-model', deployment: 'synthetic-deployment', unit: 'token', input_tokens: 7, output_tokens: 3 };
test('financial intervals use observed clocks and survive restart without inventing historical timestamps', () => {
    const f = fixture();
    f.clock(1000);
    const ledger = f.ledger();
    const id = ledger.begin('answer');
    f.clock(2000);
    ledger.tokens(id, 10, details); ledger.finish(id);
    ledger.startAudio();
    f.clock(3000);
    ledger.audio(1); ledger.stopAudio();
    const operations = Object.values(f.ledger().snapshot().operations);
    assert.equal(operations.find(item => item.service === 'stt').model, 'streaming', 'measured streaming STT must have a priceable dimension');
    const answer = operations.find((item) => item.operation === 'answer');
    assert.equal(answer.from, '1970-01-01T00:00:01.000Z');
    assert.equal(answer.until, '1970-01-01T00:00:02.000Z');
    const stt = operations.find((item) => item.operation === 'stt');
    assert.equal(stt.from, '1970-01-01T00:00:02.000Z');
    assert.equal(stt.until, '1970-01-01T00:00:03.000Z');
    assert.equal(stt.incomplete, false);
});
function fixture(extra = {}) {
    let saved = null, writes = 0, clock = 0;
    const options = { generation: 'generation-a', fresh: true, read: () => structuredClone(saved), write: (data) => { writes++; saved = structuredClone(data); }, now: () => clock, ...extra };
    return { ledger: () => new UsageLedger(options), get saved() { return saved; }, get writes() { return writes; }, clock: (value) => { clock = value; } };
}

test('provider results survive restart and duplicate callbacks never add usage twice', () => {
    const f = fixture(); const ledger = f.ledger();
    const a = ledger.begin('answer'); ledger.tokens(a, 10, details); ledger.tokens(a, 10, details); ledger.finish(a);
    const b = ledger.begin('wake'); ledger.tokens(b, 10, details); ledger.finish(b);
    ledger.tokens(a, 10, details);
    const restored = f.ledger().snapshot();
    assert.equal(restored.llm_tokens, 20); assert.equal(restored.session, 'generation-a');
    assert.equal(restored.incomplete, false);
    assert.deepEqual(Object.values(restored.operations).map((x) => x.operation).sort(), ['answer', 'wake']);
});

test('restart with an unobserved request preserves lower bounds and flags unknown billing', () => {
    const f = fixture(); const ledger = f.ledger();
    ledger.begin('minutes');
    const restored = f.ledger().snapshot();
    assert.equal(restored.incomplete, true); assert.ok(restored.unknown.includes('pending_request'));
    assert.equal(restored.operations.minutes.incomplete, true);
});

test('a provider result checkpoint before process termination remains known', () => {
    const f = fixture(); const ledger = f.ledger();
    const id = ledger.begin('answer'); ledger.tokens(id, 10, details);
    const restored = f.ledger().snapshot();
    assert.equal(restored.llm_tokens, 10); assert.equal(restored.incomplete, false);
});

test('STT checkpoints are batched by time and crash leaves the last durable lower bound incomplete', () => {
    const f = fixture(); const ledger = f.ledger(); ledger.startAudio();
    const writes = f.writes;
    for (let i = 0; i < 10; i++) ledger.audio(0.1);
    assert.equal(f.writes, writes);
    f.clock(1000); ledger.audio(0.1);
    assert.equal(f.writes, writes + 1);
    const restored = f.ledger().snapshot();
    assert.ok(restored.stt_seconds > 1); assert.equal(restored.incomplete, true);
    assert.ok(restored.unknown.includes('stt_seconds'));
});

test('clean STT close checkpoints all frames without a false unknown on restart', () => {
    const f = fixture(); const ledger = f.ledger(); ledger.startAudio(); ledger.audio(0.25); ledger.stopAudio();
    const restored = f.ledger().snapshot();
    assert.equal(restored.stt_seconds, 0.25); assert.equal(restored.incomplete, false);
});

test('checkpoint failures never throw into normal accounting callers and remain incomplete', () => {
    let alerts = 0;
    const f = fixture({ write: () => { throw new Error('synthetic disk failure'); }, onError: () => { alerts++; throw new Error('synthetic alert failure'); } });
    const ledger = f.ledger(); const id = ledger.begin('answer'); ledger.tokens(id, 10, details); ledger.finish(id);
    assert.equal(ledger.snapshot().llm_tokens, 10); assert.equal(ledger.snapshot().incomplete, true);
    assert.ok(ledger.snapshot().unknown.includes('persistence')); assert.ok(alerts > 0);
});

test('corrupt or foreign-generation ledger is preserved and missing measurements are not zero', () => {
    for (const read of [() => { throw new Error('corrupt'); }, () => ({ schema_version: 1, generation: 'foreign', usage: {} })]) {
        let writes = 0;
        const ledger = new UsageLedger({ generation: 'current', read, write: () => { writes++; } });
        ledger.persist();
        assert.equal(writes, 0); assert.equal(ledger.snapshot().llm_tokens, null); assert.equal(ledger.snapshot().incomplete, true);
    }
});

test('missing token split remains unknown instead of fabricated input/output zero', () => {
    const f = fixture(); const ledger = f.ledger(); const id = ledger.begin('wake'); ledger.tokens(id, 10); ledger.finish(id);
    const operation = Object.values(ledger.snapshot().operations).find((x) => x.total_tokens === 10);
    assert.equal(operation.input_tokens, undefined); assert.equal(operation.output_tokens, undefined);
    assert.equal(ledger.snapshot().incomplete, true);
});

test('two concurrent meetings do not share counters, request receipts or model dimensions', () => {
    const initial = { operations: {} }; const a = fixture({ generation: 'a', previous: initial }).ledger(); const b = fixture({ generation: 'b', previous: initial }).ledger();
    const id = a.begin('answer'); a.tokens(id, 10, details); a.finish(id);
    assert.equal(b.snapshot().llm_tokens, 0); assert.deepEqual(b.snapshot().operations, {});
    const id2 = a.begin('answer'); a.tokens(id2, 10, { ...details, model: 'another-model' }); a.finish(id2);
    assert.equal(Object.keys(a.snapshot().operations).length, 2);
});

test('real meeting path attributes numeric legacy callbacks to the requested operation', async () => {
    const uuid = h.uuidFor(1500);
    const m = new h.lib.meeting.Meeting({ sid: uuid.replaceAll('-', ''), uuid, generation: h.generationForUuid(uuid), status: 'created' }, h.fakeDeps());
    try {
        await m.countedChat('wake', [{ role: 'system', content: 'Decida se a frase é dirigida' }, { role: 'user', content: 'synthetic' }]);
        const operations = Object.values(m.usage().operations);
        assert.ok(operations.some((x) => x.operation === 'wake' && x.total_tokens === 10));
        assert.ok(!operations.some((x) => x.operation === 'answer'));
    } finally { m.close(); }
});
