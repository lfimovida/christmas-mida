// LF-100855 — os valores em euros só de leitura nos detalhes do processo saíam
// crus: «Valor de Aquisição 150000.00€», «Capital de Empréstimo 150000.00€»,
// «Submetido pelo consultor: 150000.00€», enquanto o imobiliário mostrava
// «300.000€». Agora os dois tipos de processo usam o MESMO formatador, o
// `formatEuros` (pt-PT: «150 000,00 €»). Dentro do input, ao editar, fica o
// número cru («150000.00»), que é o que o <input type="number"> aceita.
//
// O formatEuros agrupa à mão (como o number_format do PHP): o Intl pt-PT não
// agrupa 4 dígitos («1500,00 €»), por isso testa-se um valor de 4 E um de 6.
//
// Correr: `node --test tests/js/processDetailEuros.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { formatEuros } from '../../resources/js/lib/realEstateProcess.js';
import { loadPageModule, renderPage, plain } from './renderPage.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const NB = ' ';

test('formatEuros: 4 e 6 dígitos agrupados, 0, vazio e negativo', () => {
    assert.equal(formatEuros(1500), `1${NB}500,00${NB}€`);
    assert.equal(formatEuros('1500.00'), `1${NB}500,00${NB}€`);
    assert.equal(formatEuros(150000), `150${NB}000,00${NB}€`);
    assert.equal(formatEuros('150000.00'), `150${NB}000,00${NB}€`);
    assert.equal(formatEuros('148500.5'), `148${NB}500,50${NB}€`);
    assert.equal(formatEuros(0), `0,00${NB}€`);
    assert.equal(formatEuros(null), '—');
    assert.equal(formatEuros(''), '—');
    assert.equal(formatEuros('', NB), NB, 'o cartão mantém a caixa vazia de hoje');
    assert.equal(formatEuros(-1500), `−1${NB}500,00${NB}€`);
});

const detail = await loadPageModule('ProcessManagement/Detail.jsx');

test('DetailsCard só de leitura mostra os valores no formato pt-PT', () => {
    const html = plain(renderPage(detail.DetailsCard, {
        details: {
            financingType: '', notes: '',
            acquisitionValue: '150000.00',
            acquisitionValueSubmitted: '1500.00',
            downPayment: '1500.00',
            loanCapital: '148500.00',
        },
        proposalId: 1,
    }));
    assert.match(html, /Valor de Aquisição\s*150 000,00 €/);
    assert.match(html, /Submetido pelo consultor: 1 500,00 €/);
    assert.match(html, /Valor de Entrada\s*1 500,00 €/);
    assert.match(html, /Capital de Empréstimo\s*148 500,00 €/);
    assert.doesNotMatch(html, /\d\.\d\d€/, 'nenhum valor cru «150000.00€»');
});

test('DetailsCard sem valores mantém as caixas vazias e não escreve «—» nem «0,00 €»', () => {
    const html = plain(renderPage(detail.DetailsCard, {
        details: { financingType: '', notes: '', acquisitionValue: '', downPayment: '', loanCapital: '', acquisitionValueSubmitted: '' },
        proposalId: 1,
    }));
    assert.doesNotMatch(html, /€/);
    assert.doesNotMatch(html, /Submetido pelo consultor/);
});

const detailSrc = readFileSync(resolve(root, 'resources/js/Pages/ProcessManagement/Detail.jsx'), 'utf8');

test('os valores chegam crus ao cartão (o input edita o número, sem «€»)', () => {
    assert.doesNotMatch(detailSrc, /toFixed\(2\)\}€/);
    assert.doesNotMatch(detailSrc, /\.replace\('€', ''\)/);
    assert.match(detailSrc, /downPayment: details\.downPayment \|\| "",/);
    assert.match(detailSrc, /value=\{formData\.acquisitionValue\}/);
});

test('imobiliário: o preço só de leitura usa o mesmo formatador (formatAskingPrice → formatEuros)', () => {
    const re = readFileSync(resolve(root, 'resources/js/Pages/RealEstateProcesses/Detail.jsx'), 'utf8');
    assert.match(re, /value=\{editing \? form\.price : formatAskingPrice\(house\.price\)\}/);
    assert.doesNotMatch(re, /formatPrice\(/);
});
