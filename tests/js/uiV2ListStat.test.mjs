// LF-100767 — List Row e Stat Tile do kit 2.0 (Figma «Design System ·
// Componentes», Dados 703-5345). Ainda sem ecrãs a usá-los: o teste prova as
// regras do Figma no HTML.
//
//   node --test tests/js/uiV2ListStat.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule } from './renderPage.mjs';

// Link do Inertia como um <a> verdadeiro, com as classes, para se ver o link no HTML
const INERTIA_STUB = `
import { createElement } from 'react';
export const Link = ({ href, children, ...rest }) => createElement('a', { ...rest, href }, children);
`;
const listMod = await loadModule('Components/ui/v2/list-row.jsx', { inertiaStub: INERTIA_STUB });
const statMod = await loadModule('Components/ui/v2/stat-tile.jsx');
const { List, ListRow } = listMod;
const { StatGrid, StatTile } = statMod;
const h = React.createElement;
const html = (C, p, ...kids) => renderToStaticMarkup(h(C, p, ...kids));

// cores do tailwind.config.js (o import puxaria os plugins)
const src = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '..', '..', 'tailwind.config.js'), 'utf8');
const color = (name, shade = 'DEFAULT') => {
    const block = src.match(new RegExp(`\\b${name}: \\{([^}]*)\\}`))[1];
    return block.match(new RegExp(`(?:^|[\\s,{])'?${shade}'?: '(#[0-9A-Fa-f]{6})'`))[1];
};
const pick = (cls) => {
    if (cls === 'bg-white') return '#FFFFFF';
    const [name, shade] = cls.replace(/^(bg|text)-/, '').split('-');
    return color(name, shade);
};
const lum = (hex) => {
    const [r, g, b] = hex.match(/\w\w/g).map((x) => parseInt(x, 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

// ---------------------------------------------------------------- List Row
test('list row: <ul>/<li>, título forte numa linha, subtítulo e meta neutral-600', () => {
    const out = renderToStaticMarkup(h(List, null, h(ListRow, { title: 'Ana Martins', subtitle: 'Crédito habitação · Banco A', meta: 'há 2 dias', aside: h('span', null, 'Proposta') })));
    assert.match(out, /^<ul class="[^"]*\bdivide-y\b[^"]*\bdivide-neutral-100\b[^"]*"><li class="/);
    assert.match(out, /<p class="[^"]*\btruncate\b[^"]*\bfont-semibold\b[^"]*\btext-neutral-900\b[^"]*" title="Ana Martins">Ana Martins<\/p>/);
    assert.match(out, /<p class="[^"]*\btruncate\b[^"]*\btext-neutral-600\b[^"]*">Crédito habitação · Banco A<\/p>/);
    assert.match(out, /<div class="[^"]*\bitems-end\b[^"]*"><span>Proposta<\/span><span class="[^"]*\btext-neutral-600\b[^"]*">há 2 dias<\/span><\/div>/);
    assert.ok(ratio(color('neutral', '600'), '#FFFFFF') >= 4.5, 'texto secundário passa 4,5:1 no branco');
    assert.ok(ratio(color('neutral', '600'), color('neutral', '50')) >= 4.5, '… e no hover neutral-50');
});

test('list row: com href há UM só link, esticado sobre a linha, com foco visível', () => {
    const out = html(ListRow, { title: 'Rui Tavares', subtitle: 'Seguro de vida', href: '/leads/7', meta: 'Hoje' });
    assert.equal(out.match(/<a /g).length, 1);
    assert.match(out, /^<li class="[^"]*\brelative\b[^"]*\bhover:bg-neutral-50\b/);
    assert.match(out, /<a class="(?=[^"]*\bafter:absolute\b)(?=[^"]*\bafter:inset-0\b)(?=[^"]*focus-visible:after:ring-2\b)[^"]*" href="\/leads\/7">Rui Tavares<\/a>/);
    assert.doesNotMatch(html(ListRow, { title: 'Sem link' }), /<a |hover:bg/, 'sem href não finge ser clicável');
});

test('list row: alvo de toque ≥ 44 px; partes vazias não deixam caixas; `as` muda o elemento', () => {
    assert.match(html(ListRow, { title: 'X' }), /^<li class="[^"]*\bmin-h-11\b/);
    const bare = html(ListRow, { title: 'X', subtitle: '', meta: null, aside: false, leading: undefined });
    assert.equal(bare.match(/<div/g).length, 1, 'só a coluna do título');
    assert.match(html(ListRow, { title: 'X', meta: 0 }), />0<\/span>/, 'meta 0 é conteúdo');
    assert.match(html(ListRow, { title: 'X', as: 'div', id: 'r' }), /^<div id="r" class=/);
    assert.match(html(ListRow, { title: 'X', leading: h('span', null, 'AM') }), /<div class="shrink-0"><span>AM<\/span><\/div>/);
});

test('list row: título longo corta-se dentro da linha (min-w-0) e mostra-se inteiro no hover; a coluna da direita não come a linha', () => {
    const out = html(ListRow, { title: 'Rui Tavares — nome muito comprido', aside: h('span', null, 'Em análise'), meta: 'Hoje' });
    assert.match(out, /<div class="(?=[^"]*\bmin-w-0\b)(?=[^"]*\bflex-1\b)[^"]*"><p class="[^"]*\btruncate\b[^"]*" title="Rui Tavares — nome muito comprido">/);
    assert.match(out, /<div class="(?=[^"]*\bmax-w-\[50%\])(?=[^"]*\bshrink-0\b)(?=[^"]*\bitems-end\b)[^"]*"><span>Em análise/);
    assert.doesNotMatch(html(ListRow, { title: h('b', null, 'nó') }), / title=/, 'título que não é texto não vai para o atributo');
});

// --------------------------------------------------------------- Stat Tile
test('stat tile: <dl> em grelha 2 colunas no telemóvel, cols a partir de sm; valor inválido cai em 4', () => {
    assert.match(html(StatGrid, {}), /^<dl class="[^"]*\bgrid-cols-2\b[^"]*\bsm:grid-cols-4\b/);
    assert.match(html(StatGrid, { cols: 3 }), /\bgrid-cols-2\b[^"]*\bsm:grid-cols-3\b/);
    assert.match(html(StatGrid, { cols: 2 }), /\bsm:grid-cols-2\b/);
    assert.match(html(StatGrid, { cols: 7 }), /\bsm:grid-cols-4\b/);
});

test('stat tile: rótulo <dt> por cima do valor <dd> grande em algarismos tabulares; branco → «—»; 0 é valor', () => {
    const out = html(StatTile, { label: 'Em atraso', value: 23, tone: 'negative' });
    assert.match(out, /^<div data-stat-tile="negative" class="[^"]*"><dt class="[^"]*\btext-danger\b[^"]*">Em atraso<\/dt><dd class="(?=[^"]*\btext-2xl\b)(?=[^"]*\btabular-nums\b)[^"]*">23<\/dd><\/div>$/);
    for (const value of [null, undefined, '', false, NaN]) assert.match(html(StatTile, { label: 'L', value }), />—<\/dd>/, String(value));
    assert.match(html(StatTile, { label: 'L', value: 0 }), />0<\/dd>/);
    assert.match(out, /<dt class="[^"]*\bbreak-words\b/);
    assert.doesNotMatch(out, /<dt class="[^"]*\btruncate\b/, 'o rótulo é o significado: quebra, nunca corta');
    assert.match(html(StatTile, { label: 'L', value: 1, tone: 'positive', 'data-stat-tile': 'x' }), /data-stat-tile="positive"/, 'props não estragam o tom calculado');
});

test('stat tile: 4 tons do Figma com caixas próprias; desconhecido e nomes do prototype caem no neutral', () => {
    const tones = Object.keys(statMod.STAT_TILE_TONES);
    assert.deepEqual(tones, ['neutral', 'positive', 'negative', 'caution']);
    const box = (tone) => html(StatTile, { label: 'L', value: 1, tone }).match(/^<div data-stat-tile="(\w+)" class="([^"]*)"/).slice(1);
    assert.equal(new Set(tones.map((t) => box(t)[1])).size, 4);
    assert.deepEqual(box('xpto'), box('neutral'));
    assert.equal(box('constructor')[0], 'neutral');
    assert.match(box('neutral')[1], /\bborder\b[^"]*\bbg-white\b/);
});

test('stat tile: rótulo e valor ≥ 4,5:1 sobre o fundo de cada tom', () => {
    for (const [tone, t] of Object.entries(statMod.STAT_TILE_TONES)) {
        const bg = pick(t.box.split(' ').find((c) => c.startsWith('bg-')));
        for (const fg of [pick(t.label), pick(t.value)]) {
            assert.ok(ratio(fg, bg) >= 4.5, `${tone}: ${fg} sobre ${bg} = ${ratio(fg, bg).toFixed(2)}:1`);
        }
    }
});
