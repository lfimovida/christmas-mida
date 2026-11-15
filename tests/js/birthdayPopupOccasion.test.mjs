// LF-1410 — o pop-up de aniversários diz em que dia fazem anos os que vêm
// antecipados (sexta → sábado/domingo); os de hoje continuam «hoje».
//
//   node --test tests/js/birthdayPopupOccasion.test.mjs

import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const src = readFileSync(new URL('../../resources/js/Components/Homepage/BirthdayPopup.jsx', import.meta.url), 'utf8');

test('cada linha diz o dia quando não é hoje', () => {
    assert.match(src, /\{c\.occasion && <p[^>]*>Faz anos \{c\.occasion\}<\/p>\}/);
});

test('o título e a frase de um só cliente usam o dia, por omissão «hoje»', () => {
    assert.match(src, /Faz anos \{single\.occasion \|\| 'hoje'\}/);
    assert.match(src, /celebra \{single\.occasion \|\| 'hoje'\} o seu aniversário/);
});

test('o título de vários muda só quando há dias não úteis antecipados', () => {
    assert.match(src, /hasAhead \? 'Aniversários de hoje e dos dias não úteis seguintes' : 'Fazem anos hoje'/);
});
