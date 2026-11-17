// LF-100369 D3 — a pesquisa das Comissões do Consultor passa a filtrar os
// resumos mensais (a lista que o ecrã desenha). Antes o texto não chegava a
// nada que fosse desenhado: com «zzzzqqq» os 4 meses ficavam à vista.
//
// Correr: `node tests/js/commissionSummarySearch.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { filterMonthlySummaries } from '../../resources/js/lib/commissionSummarySearch.js';

const S = [
    { id: 1, month: 3, year: 2026, status: 'paid' },
    { id: 2, month: 4, year: 2026, status: 'pending-payment' },
    { id: 3, month: 3, year: 2025, status: 'pending-receipt' },
    { id: 4, month: 12, year: 2025, status: 'paid' },
];
const ids = (list) => list.map((s) => s.id);

test('pesquisa vazia devolve todos', () => {
    assert.deepEqual(ids(filterMonthlySummaries(S, '')), [1, 2, 3, 4]);
    assert.deepEqual(ids(filterMonthlySummaries(S, '   ')), [1, 2, 3, 4]);
});

test('mês por nome, sem acentos nem maiúsculas; com ano estreita', () => {
    assert.deepEqual(ids(filterMonthlySummaries(S, 'MARCO')), [1, 3], 'âncora: «marco» acha março (acento dobrado)');
    assert.deepEqual(ids(filterMonthlySummaries(S, 'março 2026')), [1], 'todas as palavras têm de bater');
});

test('estado e mês numérico', () => {
    assert.deepEqual(ids(filterMonthlySummaries(S, 'pago')), [1, 4]);
    assert.deepEqual(ids(filterMonthlySummaries(S, 'pendente de pagamento')), [2]);
    assert.deepEqual(ids(filterMonthlySummaries(S, '12/2025')), [4]);
    assert.deepEqual(ids(filterMonthlySummaries(S, '03/2025')), [3]);
});

test('texto que não existe: nada (era aqui que o ecrã mostrava tudo)', () => {
    assert.equal(filterMonthlySummaries(S, 'março').length, 2, 'âncora: há correspondências antes do texto absurdo');
    assert.deepEqual(filterMonthlySummaries(S, 'zzzzqqq'), []);
});

test('entradas estranhas não rebentam', () => {
    assert.deepEqual(filterMonthlySummaries(null, 'x'), []);
    assert.deepEqual(ids(filterMonthlySummaries(S, null)), [1, 2, 3, 4]);
});

// A função certa não serve de nada se o ecrã desenhar outra lista (foi esse o
// defeito original). O componente é pesado demais para o harness (Radix,
// diálogos, useForm); verifica-se a ligação na fonte.
import { readFileSync } from 'node:fs';
test('ComissaoMonth desenha a lista FILTRADA', () => {
    const src = readFileSync(new URL('../../resources/js/Components/Comissoes/ComissaoMonth.jsx', import.meta.url), 'utf8');
    assert.match(src, /const sortedMonthlySummaries = filterMonthlySummaries\(allMonthlySummaries, searchPolicy\)/);
    assert.match(src, /<TabContentMonthlySummaries[^>]*monthlySummaries=\{sortedMonthlySummaries\}/);
    assert.match(src, /value=\{searchPolicy\}[\s\S]*?onChange=\{\(e\) => setSearchPolicy\(e\.target\.value\)\}/);
});
