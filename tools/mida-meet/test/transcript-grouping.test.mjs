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
