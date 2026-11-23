// LF-100731 (Plataforma 2.0) — Sparkline, ProgressBar e BarColumns
// (Components/ui/v2), sem biblioteca de gráficos.
//
//   node tests/js/uiV2Charts.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule } from './renderPage.mjs';

const inertiaStub = `import React from 'react';
export const Link = React.forwardRef(({ href, children, ...p }, ref) => React.createElement('a', { href, ref, ...p }, children));
export const router = { on() { return () => {}; } };
export const usePage = () => ({ props: {} });`;
const ui = await loadModule('Components/ui/v2/index.js', { inertiaStub });
const h = React.createElement;
const html = (el) => renderToStaticMarkup(el);

// ── Sparkline ───────────────────────────────────────────────────────────────
test('Sparkline: decorativa por omissão; com label é uma imagem com nome; tom na linha', () => {
    const out = html(h(ui.Sparkline, { values: [0, 10], tone: 'positive' }));
    assert.match(out, /^<svg aria-hidden="true" focusable="false" viewBox="0 0 64 24"/);
    assert.match(out, /points="0,22 64,2"/);
    assert.match(out, /class="stroke-status-positive"/);
    const named = html(h(ui.Sparkline, { values: [3, 1, 2], label: 'Leads nos últimos 3 meses: a descer' }));
    assert.match(named, /^<svg role="img" aria-label="Leads nos últimos 3 meses: a descer"/);
    assert.ok(!named.includes('aria-hidden'));
    assert.match(html(h(ui.Sparkline, { values: [1, 2], tone: 'inexistente' })), /stroke-status-neutral/);
});

test('Sparkline: com menos de 2 números não desenha nada', () => {
    assert.equal(html(h(ui.Sparkline, { values: [5] })), '');
    assert.equal(html(h(ui.Sparkline, { values: [null, '', 4] })), '');
    assert.equal(html(h(ui.Sparkline, {})), '');
});

test('KpiTile continua a desenhar a linha (agora pelo Sparkline), na cor da variação', () => {
    const out = html(h(ui.KpiTile, { label: 'Prémios', value: '760 €', trend: [1, 3], delta: { direction: 'down', value: '2%' } }));
    const svgCls = out.match(/<svg aria-hidden="true"[^>]*class="([^"]*)"/)[1].split(/\s+/);
    for (const c of ['mb-1', 'h-6', 'w-16']) assert.ok(svgCls.includes(c), c);
    assert.match(out, /stroke-status-negative/);
    assert.ok(!html(h(ui.KpiTile, { label: 'x', value: '1', trend: [1] })).includes('<svg'));
});

// ── ProgressBar ─────────────────────────────────────────────────────────────
test('clampPercent: limita a 0..100, respeita max, sem número → null', () => {
    assert.equal(ui.clampPercent(76), 76);
    assert.equal(ui.clampPercent(3, 5), 60);
    assert.equal(ui.clampPercent(140), 100);
    assert.equal(ui.clampPercent(-5), 0);
    assert.equal(ui.clampPercent(0), 0);
    assert.equal(ui.clampPercent(null), null);
    assert.equal(ui.clampPercent(''), null);
    assert.equal(ui.clampPercent('abc'), null);
    assert.equal(ui.clampPercent(3, 0), null, 'max 0 não divide por zero');
});

test('ProgressBar: role=progressbar com valor, mínimo, máximo e nome; calha 4 px; preenchimento na largura certa', () => {
    const out = html(h(ui.ProgressBar, { value: 760, max: 1000, label: 'Compromisso do mês' }));
    assert.match(out, /^<div role="progressbar" aria-label="Compromisso do mês" aria-valuemin="0" aria-valuemax="100" aria-valuenow="76"/);
    assert.match(out, /class="h-1 w-full overflow-hidden rounded-full bg-chart-track"/);
    assert.match(out, /<div class="h-full rounded-full bg-status-accent" style="width:76%"><\/div>/);
});

test('ProgressBar: cada tom tem a sua cor; tom desconhecido → accent', () => {
    for (const [tone, cls] of Object.entries(ui.PROGRESS_TONES)) {
        assert.match(html(h(ui.ProgressBar, { value: 50, tone, label: 'x' })), new RegExp(`class="h-full rounded-full ${cls}"`), tone);
    }
    assert.deepEqual(Object.keys(ui.PROGRESS_TONES), ['accent', 'positive', 'negative', 'caution', 'inverse']);
    assert.match(html(h(ui.ProgressBar, { value: 50, tone: 'nada', label: 'x' })), /bg-status-accent/);
});

test('ProgressBar: 0 e sem valor não desenham preenchimento; sem valor também não diz aria-valuenow', () => {
    const zero = html(h(ui.ProgressBar, { value: 0, label: 'x' }));
    assert.match(zero, /aria-valuenow="0"/);
    assert.ok(!zero.includes('style='));
    const none = html(h(ui.ProgressBar, { value: null, label: 'x' }));
    assert.ok(!none.includes('aria-valuenow'), 'indeterminado, não 0%');
    assert.ok(!none.includes('style='));
    assert.match(html(h(ui.ProgressBar, { value: 250, label: 'x' })), /style="width:100%"/);
});

test('ProgressBar: labelledBy substitui o aria-label; valueText passa ao aria-valuetext', () => {
    const out = html(h(ui.ProgressBar, { value: 3, max: 5, label: 'ignorado', labelledBy: 'docs-t', valueText: '3 de 5 documentos' }));
    assert.match(out, /aria-labelledby="docs-t"/);
    assert.ok(!out.includes('aria-label="ignorado"'));
    assert.match(out, /aria-valuetext="3 de 5 documentos"/);
    assert.match(out, /aria-valuenow="60"/);
});

// ── BarColumns ──────────────────────────────────────────────────────────────
test('barHeights: escala do zero ao maior; >0 nunca abaixo de 2 px; negativos = 0; sem valor = null', () => {
    assert.deepEqual(ui.barHeights([40, 80], 80), [40, 80]);
    assert.deepEqual(ui.barHeights([1, 1000], 80), [2, 80]);
    assert.deepEqual(ui.barHeights([-5, 10], 80), [0, 80]);
    assert.deepEqual(ui.barHeights([null, '', 'x', 5], 80), [null, null, null, 80]);
    assert.deepEqual(ui.barHeights([0, 0], 80), [0, 0], 'tudo a zero não divide por zero');
    assert.deepEqual(ui.barHeights([], 80), []);
});

const MESES = [
    { label: 'Jan', value: 410 },
    { label: 'Fev', value: 1382 },
    { label: 'Mar', value: null },
    { label: 'Abr', value: 0 },
    { label: 'Mai', value: 690 },
    { label: 'Jun', value: 760, active: true },
];

test('BarColumns: lista com nome; cada item lê «mês: valor» (e «este mês» na ativa); o visível é aria-hidden', () => {
    const out = html(h(ui.BarColumns, { data: MESES, caption: 'Prémios por mês' }));
    assert.match(out, /^<ul role="list" aria-label="Prémios por mês" class="flex items-end gap-2">/);
    assert.equal(out.match(/<li /g).length, 6);
    assert.match(out, /<span class="sr-only">Fev: 1.382<\/span>/, 'milhares com ponto (formatCountPt)');
    assert.match(out, /<span class="sr-only">Mar: sem dados<\/span>/);
    assert.match(out, /<span class="sr-only">Jun: 760, este mês<\/span>/);
    for (const li of out.match(/<li[^]*?<\/li>/g)) {
        const visible = li.replace(/<span class="sr-only">.*?<\/span>/, '');
        assert.ok(!/>[^<\s]+</.test(visible.replace(/<span aria-hidden="true"[^]*$/, '')), 'nada visível fora do aria-hidden');
        assert.equal(li.match(/<span aria-hidden="true"/g).length, 2);
    }
});

test('BarColumns: a ativa a dourado, as outras chart/bar; alturas em px; sem valor → «—» sem coluna; 0 sem coluna', () => {
    const out = html(h(ui.BarColumns, { data: MESES, caption: 'x', plotHeight: 80 }));
    const items = out.match(/<li[^]*?<\/li>/g);
    assert.match(items[1], /bg-chart-bar"[^>]*style="height:80px"/, 'Fev é a maior');
    assert.match(items[0], /style="height:24px"/, '410/1382·80 ≈ 24');
    assert.ok(!items[2].includes('bg-chart-bar'), 'Mar sem coluna');
    assert.match(items[2], />—<\/span>/);
    assert.ok(!items[3].includes('bg-chart-bar'), 'Abr = 0 sem coluna');
    assert.match(items[3], />0<\/span>/);
    assert.match(items[5], /bg-chart-bar-active/);
    assert.match(items[5], /font-semibold text-fg-primary/);
    assert.ok(!items[0].includes('bg-chart-bar-active'));
    assert.equal((out.match(/bg-chart-bar-active/g) || []).length, 1);
    assert.match(items[0], /style="height:100px"/, 'caixa = coluna maior + linha do número');
});

test('BarColumns: entradas null ignoradas; meses repetidos não colidem', () => {
    const out = html(h(ui.BarColumns, { data: [{ label: 'Jan', value: 1 }, null, { label: 'Jan', value: 2 }], caption: 'x' }));
    assert.equal(out.match(/<li /g).length, 2);
});

test('BarColumns: -0,4 lê-se «0» (não «-0») no número e no texto acessível; -1,4 continua «-1»', () => {
    const out = html(h(ui.BarColumns, { data: [{ label: 'A', value: -0.4 }, { label: 'B', value: -1.4 }], caption: 'x' }));
    const [a, b] = out.match(/<li[^]*?<\/li>/g);
    assert.match(a, /<span class="sr-only">A: 0<\/span>/);
    assert.match(a, /tabular-nums[^"]*">0<\/span>/);
    assert.ok(!/(>|: )-0</.test(a), 'sem «-0»');
    assert.match(b, /<span class="sr-only">B: -1<\/span>/);
    assert.match(b, /tabular-nums[^"]*">-1<\/span>/);
});

test('BarColumns: formatValue, activeText e dados vazios', () => {
    const out = html(h(ui.BarColumns, { data: [{ label: 'Jun', value: 5229.5, active: true }], caption: 'x', formatValue: (v) => `${v} €`, activeText: 'mês corrente' }));
    assert.match(out, /Jun: 5229.5 €, mês corrente/);
    assert.equal(html(h(ui.BarColumns, { caption: 'x' })), '<ul role="list" aria-label="x" class="flex items-end gap-2"></ul>');
    assert.equal(html(h(ui.BarColumns, { data: null, caption: 'x' })), '<ul role="list" aria-label="x" class="flex items-end gap-2"></ul>');
});
