import { test } from 'node:test';
import assert from 'node:assert/strict';
import { groupLines } from '../lib/report.js';

const frag = (speaker, rel, text, end = rel + 0.3) => ({ speaker, rel, end, text });

test('one-word fragments of the same speaker become one sentence-level line', () => {
    const out = groupLines([frag('Ana', 0, 'Bom'), frag('Ana', 0.5, 'dia,'), frag('Ana', 1, 'pessoal'), frag('Ana', 1.5, '.')]);
    assert.equal(out.length, 1);
    assert.equal(out[0].text, 'Bom dia, pessoal.');
    assert.equal(out[0].rel, 0);
    assert.equal(out[0].end, 1.8);
});

test('speaker change, long silence, assistant lines and missing times keep lines apart', () => {
    const out = groupLines([
        frag('Ana', 0, 'Olá'), frag('Rui', 0.5, 'olá'), frag('Rui', 20, 'depois'),
        { speaker: 'Rui', rel: 20.5, text: 'sim', mida: true }, { speaker: 'Rui', rel: null, text: 'x' },
    ]);
    assert.deepEqual(out.map((l) => l.text), ['Olá', 'olá', 'depois', 'sim', 'x']);
});

test('merged lines stay under the length cap and the input is not mutated', () => {
    const input = Array.from({ length: 200 }, (_, i) => frag('Ana', i * 0.4, 'palavra'));
    const out = groupLines(input);
    assert.ok(out.length > 1 && out.every((l) => l.text.length < 520));
    assert.equal(input[0].text, 'palavra');
});

test('fragments delivered out of order are sorted by time before grouping, never joined backwards', () => {
    const out = groupLines([frag('Ana', 10, 'DEPOIS'), frag('Ana', 0, 'ANTES')]);
    assert.deepEqual(out.map((l) => l.text), ['ANTES', 'DEPOIS']);
    const close = groupLines([frag('Ana', 1.0, 'mundo'), frag('Ana', 0.5, 'Olá')]);
    assert.deepEqual(close.map((l) => l.text), ['Olá mundo']);
    assert.equal(close[0].rel, 0.5);
});

test('equal timestamps keep input order; untimed or invalid fragments keep their place and are never merged', () => {
    const same = groupLines([frag('Ana', 2, 'um', 2), frag('Ana', 2, 'dois', 2), frag('Rui', 2, 'três', 2)]);
    assert.deepEqual(same.map((l) => l.text), ['um dois', 'três']);
    const mixed = groupLines([frag('Ana', 5, 'a'), { speaker: 'Ana', rel: null, text: 'sem tempo' }, { speaker: 'Ana', rel: NaN, text: 'nan' }, frag('Ana', 1, 'z')]);
    assert.deepEqual(mixed.map((l) => l.text), ['z', 'a', 'sem tempo', 'nan']);
    assert.deepEqual(groupLines([]), []);
});

test('LF-100703 (t44 J1): an untimed fragment before any timed one goes last, a later one keeps its place', () => {
    const out = groupLines([{ speaker: 'Eva', rel: null, text: 'antes' }, frag('Ana', 0, 'Bom'), { speaker: 'Rui', rel: null, text: 'meio' }, frag('Ana', 30, 'fim')]);
    assert.deepEqual(out.map((l) => l.text), ['Bom', 'meio', 'fim', 'antes']);
});
