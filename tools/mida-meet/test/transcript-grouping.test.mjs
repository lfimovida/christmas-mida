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

// LF-1780: cross-talk (12/11 meeting, 64:24-64:27) arrives as two speakers' words interleaved; each
// speaker's turn is joined back so the minutes can tell who said «vou contactar».
test('interleaved cross-talk is joined back per speaker', () => {
    const out = groupLines([
        frag('André', 0, 'Ainda'), frag('Francisco', 0, 'ter'), frag('André', 0.2, 'não...'), frag('Francisco', 0.3, 'a comunicação.'),
        frag('André', 2, 'Tenho'), frag('Francisco', 2, 'Dizem-me'), frag('André', 2.1, 'uma lista'), frag('Francisco', 2.2, 'uma coisa.'),
        frag('André', 3, 'de'), frag('Francisco', 3, 'Sim.'), frag('André', 3.1, 'empresas já e vou contactar.'),
    ]);
    assert.deepEqual(out.map((l) => `${l.speaker}: ${l.text}`), [
        'André: Ainda não...',
        'Francisco: ter a comunicação.',
        'André: Tenho uma lista de empresas já e vou contactar.',
        'Francisco: Dizem-me uma coisa. Sim.',
    ]);
});

test('cross-talk joining stops at a long pause, at Mida speaking and beyond three lines back', () => {
    const pause = groupLines([frag('Ana', 0, 'um'), frag('Rui', 1, 'dois'), frag('Ana', 10, 'três')]);
    assert.deepEqual(pause.map((l) => l.text), ['um', 'dois', 'três']);
    const mida = groupLines([frag('Ana', 0, 'um'), { speaker: 'Mida', rel: 0.5, text: 'olá', mida: true }, frag('Ana', 1, 'dois')]);
    assert.deepEqual(mida.map((l) => l.text), ['um', 'olá', 'dois']);
    const far = groupLines([frag('Ana', 0, 'a'), frag('Rui', 0.1, 'b'), frag('Eva', 0.2, 'c'), frag('Zé', 0.3, 'd'), frag('Lu', 0.4, 'e'), frag('Ana', 0.5, 'f')]);
    assert.deepEqual(far.map((l) => l.text), ['a', 'b', 'c', 'd', 'e', 'f']);
});

// Adversarial review of #1094: an ordinary question -> answer -> next question at normal pace must keep its
// order, or «Eu.» would read as the answer to the second question.
test('a closed turn is never joined back across an answer', () => {
    const f = (speaker, rel, text, end) => ({ speaker, rel, end, text });
    const out = groupLines([f('Ana', 0, 'Quem trata da proposta?', 1.5), f('Rui', 2, 'Eu.', 2.4),
        f('Ana', 3, 'Ótimo. E o contrato fica com quem?', 4.5), f('Eva', 5, 'Eu trato.', 5.5)]);
    assert.deepEqual(out.map((l) => `${l.speaker}: ${l.text}`), [
        'Ana: Quem trata da proposta?', 'Rui: Eu.', 'Ana: Ótimo. E o contrato fica com quem?', 'Eva: Eu trato.',
    ]);
    // Not cross-talk either: an unfinished fragment followed by a reply after a normal pause.
    const paced = groupLines([f('Ana', 0, 'Então o contrato', 1), f('Rui', 2, 'Sim', 2.3), f('Ana', 3, 'fica comigo', 3.5)]);
    assert.deepEqual(paced.map((l) => l.text), ['Então o contrato', 'Sim', 'fica comigo']);
});

test('Mida speaking (passed as midaTimes) blocks a cross-talk join', () => {
    const lines = [frag('Ana', 0, 'Eu'), frag('Rui', 0.2, 'ok'), frag('Ana', 0.4, 'trato disso.')];
    assert.deepEqual(groupLines(lines).map((l) => l.text), ['Eu trato disso.', 'ok']);
    assert.deepEqual(groupLines(lines, { midaTimes: [0.3] }).map((l) => l.text), ['Eu', 'ok', 'trato disso.']);
});
