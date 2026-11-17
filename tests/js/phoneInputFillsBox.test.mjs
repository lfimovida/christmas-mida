// LF-100860: no PhoneInput o padding vertical tem de estar no campo do número e
// não na caixa, senão um toque no topo ou no fundo da caixa não foca o campo
// (era um alvo de 24 px dentro de uma caixa de 42).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const src = readFileSync(resolve(root, 'resources/js/Components/PhoneInput.jsx'), 'utf8');
const list = (name) => {
    const m = src.match(new RegExp(`const ${name} = \\[([\\s\\S]*?)\\]\\.filter`));
    assert.ok(m, name);
    return [...m[1].matchAll(/'([^']+)'/g)].map((x) => x[1]);
};

test('a caixa não tem padding vertical; é flex para o campo a esticar', () => {
    const w = list('wrapperClasses');
    assert.ok(w.includes('py-0') && !w.includes('py-2') && w.includes('flex'), w.join(' '));
});

test('o campo do número leva o padding vertical', () => {
    const i = list('inputClasses');
    assert.ok(i.includes('py-2') && !i.includes('py-0'), i.join(' '));
});
