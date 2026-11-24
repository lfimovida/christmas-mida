// LF-1687 (Plataforma 2.0, C1) — a página inicial 2.0 do CEO (Pages/Home2/Ceo.jsx)
// desenha cada bloco a partir de `ceoHome` e só esse: um bloco null não aparece,
// os estados vazios são as frases pt-PT da spec (§6), cada botão/ligação leva ao
// URL que o servidor deu, e os alvos de toque do telemóvel têm 44 px.
//
//   node --test tests/js/home2Ceo.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));

// O <Link> do Inertia como <a>, para se lerem os hrefs.
const inertiaStub = `import React from 'react';
export const Link = ({ href, children, ...p }) => React.createElement('a', { href, ...p }, children);
export const Head = () => null;
export const router = { on() { return () => {}; } };
export const usePage = () => ({ props: {} });`;

const page = await loadModule('Pages/Home2/Ceo.jsx', {
    inertiaStub,
    replaceModules: { 'Layouts/AuthenticatedLayout': resolve(here, 'stubs/PassThroughLayoutStub.jsx') },
});
const Ceo = page.default;
const html = (ceoHome) => renderToStaticMarkup(React.createElement(Ceo, { auth: { user: { id: 1, name: 'Francisco Barbosa' } }, ceoHome }));

const months = (values) => ['Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov'].map((label, i) => ({ key: `2026-${6 + i}`, label, value: values[i] }));

const FULL = {
    today: '2026-11-13',
    monthName: 'novembro',
    can: { production: true, credit: true, wallets: true, atRisk: true, ranking: true, mida: true },
    premiums: { ytd: 51872, month: 6240, months: months([7110, 8020, 7480, 6890, 7450, 6240]), previousSameDays: 5570, previousMonthName: 'outubro', deltaPct: 12, url: '/painel/producao' },
    credit: { rolling12: 2870000, target: 375000, month: 534110, months: months([421000, 612500, 398300, 287900, 476200, 534110]), previousSameDays: 600000, previousMonthName: 'outubro', deltaPct: -11, url: '/painel/credito' },
    wallet: { policies: 1340, trend: [1190, 1222, 1260, 1288, 1311, 1340], overdue: { policies: 12, url: '/lembretes/apolices-em-risco' }, url: '/painel/carteiras?mode=god' },
    needsYou: {
        total: 14,
        groups: [
            { key: 'credit_without_gc', count: 11, items: [{ key: 'credit_without_gc', title: '11 processos de crédito sem gestora', subtitle: 'Chegaram sem gestora atribuída.', actionLabel: 'Distribuir', url: '/processos/sem-gestora', subjectType: 'credit_unassigned', subjectId: 0 }] },
            { key: 'leads_unowned_24h', count: 3, items: [{ key: 'leads_unowned_24h', title: '3 leads sem dono há mais de 24 h', subtitle: 'Ninguém as apanhou no centro.', actionLabel: 'Distribuir', url: '/leads?origin=centro_lf', subjectType: 'lead_pool', subjectId: 0 }] },
        ],
    },
    mida: { summary: 'A semana fechou com 18 apólices e 3 escrituras. Há 2 coisas que só tu podes decidir hoje.', questions: ['Como fechou a semana por área?', 'Quem precisa de apoio na rede?', 'Prepara a reunião de direção'] },
    top: { monthName: 'outubro', rows: [{ name: 'Ana Ribeiro', value: 1240 }, { name: 'Sara Teixeira', value: 980 }, { name: 'Pedro Antunes', value: 760 }], url: '/ranking' },
};

const EMPTY = {
    ...FULL,
    premiums: { ...FULL.premiums, ytd: 0, month: 0, months: months([0, 0, 0, 0, 0, 0]), previousSameDays: 0, deltaPct: null },
    credit: { ...FULL.credit, rolling12: 0, month: 0, months: months([0, 0, 0, 0, 0, 0]), previousSameDays: 0, deltaPct: null },
    wallet: { ...FULL.wallet, policies: 0, trend: [0, 0, 0, 0, 0, 0], overdue: null },
    needsYou: { total: 0, groups: [] },
    mida: null,
    top: { ...FULL.top, rows: [] },
};

test('«Ouvir» só com a permissão de voz da Mida (midaVoice) E um navegador que fala', () => {
    assert.equal(page.canListen(true, true), true);
    assert.equal(page.canListen(false, true), false, 'sem midaVoice o botão não aparece');
    assert.equal(page.canListen(undefined, true), false);
    assert.equal(page.canListen(true, false), false);
    assert.doesNotMatch(html(FULL), /Ouvir/, 'o primeiro render (SSR) nunca desenha o botão');
});

test('ajudantes: dinheiro pt-PT (ponto nos milhares, M€ a partir do milhão) e linhas do motor achatadas', () => {
    assert.equal(page.money(51872), '51.872 €');
    assert.equal(page.money(2870000), '2,87 M€');
    assert.equal(page.money(0), '0 €');
    assert.equal(page.money(null), '0 €');
    assert.equal(page.needsYouRows(FULL.needsYou).length, 2);
    assert.deepEqual(page.needsYouRows(null), []);
    assert.match(page.lisbonTime(new Date('2026-11-13T08:30:00Z')), /^\d{2}:\d{2}$/);
});

test('com dados: três indicadores com ligação, as linhas de B3 com o botão, os gráficos de 6 barras e a coluna lateral', () => {
    const out = html(FULL);
    // B2
    assert.match(out, /href="\/painel\/producao"[^>]*>Prémios de seguros</);
    assert.match(out, /href="\/painel\/credito"[^>]*>Crédito escriturado</);
    assert.match(out, /href="\/painel\/carteiras\?mode=god"[^>]*>Carteira</);
    assert.match(out, /51\.872 €/);
    assert.match(out, /6\.240 € em novembro/);
    assert.match(out, /2,87 M€/);
    assert.match(out, /Meta 375\.000 € por consultor · últimos 12 meses/);
    assert.match(out, /1\.340 apólices/);
    assert.match(out, /href="\/lembretes\/apolices-em-risco"[^>]*>12 em atraso de pagamento</);
    assert.equal((out.match(/<polyline/g) || []).length, 3, 'uma linha de tendência por indicador');
    // B3
    assert.match(out, /Só tu podes decidir/);
    assert.match(out, /Abres, confirmas, segue\./);
    assert.match(out, /11 processos de crédito sem gestora/);
    assert.match(out, /href="\/processos\/sem-gestora"[^>]*aria-label="Distribuir: 11 processos de crédito sem gestora"/);
    assert.match(out, /href="\/leads\?origin=centro_lf"/);
    assert.doesNotMatch(out, /Nada à espera de si/);
    // B4 / B5
    assert.match(out, /href="\/painel\/producao"[^>]*>Prémios de seguros · por mês</);
    assert.match(out, /href="\/painel\/credito"[^>]*>Crédito escriturado · por mês</);
    assert.match(out, /▲ <\/span><span class="sr-only">subiu <\/span>12% vs\. outubro/);
    assert.match(out, /▼ <\/span><span class="sr-only">desceu <\/span>11% vs\. outubro/);
    assert.equal((out.match(/bg-chart-bar-active/g) || []).length, 2, 'o mês atual destacado em cada gráfico');
    assert.equal((out.match(/bg-chart-bar"/g) || []).length, 10, 'cinco barras neutras por gráfico');
    assert.match(out, /role="img" aria-label="Jun: 7\.110 €, Jul: 8\.020 €/);
    // B6 — duas vezes: uma para < 1024 (a seguir aos indicadores), outra na coluna lateral.
    assert.equal((out.match(/A semana fechou com 18 apólices/g) || []).length, 2);
    assert.match(out, /<section aria-labelledby="[^"]*" class="[^"]*lg:hidden/);
    assert.match(out, /<section aria-labelledby="[^"]*" class="[^"]*hidden lg:block/);
    assert.match(out, /Como fechou a semana por área\?/);
    assert.match(out, /placeholder="Pede à Mida…"/);
    assert.doesNotMatch(out, /Preparei as 4 decisões|Já tratei hoje/, 'B8 fica fora da v1');
    // B7
    assert.match(out, /Top 3 · outubro · seguros/);
    assert.match(out, /Ana Ribeiro<\/span><span[^>]*>1\.240 €/);
    assert.match(out, /href="\/ranking"[^>]*>Ver ranking</);
    // Sem saudação própria: a banda 2.0 já a dá (Q3 a).
    assert.doesNotMatch(out, /Bom dia|Boa tarde|Boa noite/);
});

test('estados vazios (§6) e blocos ausentes', () => {
    const out = html(EMPTY);
    assert.match(out, /Nada à espera de si\. Bom trabalho\./);
    assert.equal((out.match(/Ainda sem produção nestes meses\./g) || []).length, 2);
    assert.match(out, /Sem vendas registadas em outubro\./);
    assert.doesNotMatch(out, /em atraso de pagamento/);
    assert.doesNotMatch(out, /Pede à Mida/, 'sem Mida a coluna lateral só tem o Top 3');
    assert.match(out, /0 apólices/);
    assert.doesNotMatch(out, /vs\. outubro/, 'sem base de comparação não há variação');

    // Um bloco que o utilizador não pode abrir não se desenha (SuperAdmin sem ranking, por ex.).
    const partial = html({ ...EMPTY, top: null, wallet: null, needsYou: null });
    assert.doesNotMatch(partial, /Top 3|Carteira|Só tu podes decidir/);
    assert.match(partial, /Prémios de seguros/);

    // Sem nada (prop ausente) não rebenta.
    assert.match(html(undefined), /Página inicial/);
});

test('alvos de toque: botões de 44 px no telemóvel (min-h-11 → sm:min-h-8), ligações com folga vertical', () => {
    const out = html(FULL);
    assert.match(out, /aria-label="Distribuir: 11 processos[^"]*" class="[^"]*min-h-11[^"]*sm:min-h-8/);
    assert.match(out, /href="\/ranking"[^>]*class="[^"]*-my-3\.5 py-3\.5[^"]*sm:my-0 sm:py-0/);
    for (const m of out.matchAll(/<button[^>]*class="([^"]*)"/g)) {
        assert.ok(/\bmin-h-11\b|\bh-11\b/.test(m[1]), `botão sem 44 px: ${m[1]}`);
    }
});
