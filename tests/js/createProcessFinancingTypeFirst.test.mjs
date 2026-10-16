// LF-1494 — «Criar Novo Processo»: the financing type comes first, because it
// decides which people the form asks for; switching type never drops a person
// (the 2º titular becomes managing partner 2 and back). Ricardo, 14/10.
//
// Run: `node tests/js/createProcessFinancingTypeFirst.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const page = readFileSync(resolve(root, 'resources/js/Pages/ProcessManagement/Create.jsx'), 'utf8');
const at = (text) => page.indexOf(text);

test('the type section comes before the people and the amounts', () => {
    const type = at('>Tipo de Financiamento</h3>');
    assert.ok(type > 0);
    assert.ok(type < at('{isCompany && companySections}'));
    assert.ok(at('{isCompany && companySections}') < at('>Informações do Cliente</h3>'));
    assert.ok(at('>Informações do Cliente</h3>') < at('>Informações do Financiamento</h3>'));
    assert.strictEqual(page.match(/value=\{data\.financing_type\}/g).length, 1, 'one type select only');
});

test('switching type carries the 2º titular over as managing partner 2, and back', () => {
    assert.match(page, /onChange=\{\(e\) => changeFinancingType\(e\.target\.value\)\}/);
    assert.match(page, /partners: hasSecond \? \[second, \.\.\.d\.partners\] : d\.partners/);
    assert.match(page, /second_holder_name: first\.name/);
});
