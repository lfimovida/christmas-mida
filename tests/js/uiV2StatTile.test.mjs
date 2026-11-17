// LF-100767 — Stat Tile do kit 2.0 (Figma «Design System · Componentes»,
// Dados 703-5345). Ainda sem ecrãs a usá-lo: o teste prova as regras do Figma
// no HTML. (O List Row vive no #999 / LF-100728, com seleção para a DataTable.)
//
//   node --test tests/js/uiV2StatTile.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { loadModule } from './renderPage.mjs';

const statMod = await loadModule('Components/ui/v2/stat-tile.jsx');
const { StatGrid, StatTile } = statMod;
const h = React.createElement;
const html = (C, p, ...kids) => renderToStaticMarkup(h(C, p, ...kids));

// cores do design-tokens.js (bg-surface-* / text-fg-*; os hex já não estão no tailwind.config.js)
const { semantic } = await import(pathToFileURL(join(resolve(dirname(fileURLToPath(import.meta.url)), '..', '..'), 'design-tokens.js')).href);
const pick = (cls) => {
    const [, util, rest] = cls.match(/^(bg|text)-(.+)$/);
    const group = util === 'bg' ? 'surface' : 'fg';
    const hex = semantic[group][rest.slice(group.length + 1) || 'DEFAULT'];
    assert.ok(hex, `token resolvido: ${cls}`);
    return hex;
};
const lum = (hex) => {
    const [r, g, b] = hex.match(/\w\w/g).map((x) => parseInt(x, 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

// --------------------------------------------------------------- Stat Tile
test('stat tile: <dl> em grelha 2 colunas no telemóvel, cols a partir de sm; valor inválido cai em 4', () => {
    assert.match(html(StatGrid, {}), /^<dl class="[^"]*\bgrid-cols-2\b[^"]*\bsm:grid-cols-4\b/);
    assert.match(html(StatGrid, { cols: 3 }), /\bgrid-cols-2\b[^"]*\bsm:grid-cols-3\b/);
    assert.match(html(StatGrid, { cols: 2 }), /\bsm:grid-cols-2\b/);
    assert.match(html(StatGrid, { cols: 7 }), /\bsm:grid-cols-4\b/);
});

test('stat tile: rótulo <dt> por cima do valor <dd> grande em algarismos tabulares; branco → «—»; 0 é valor', () => {
    const out = html(StatTile, { label: 'Em atraso', value: 23, tone: 'negative' });
    assert.match(out, /^<div data-stat-tile="negative" class="[^"]*"><dt class="[^"]*\btext-fg-negative\b[^"]*">Em atraso<\/dt><dd class="(?=[^"]*\btext-2xl\b)(?=[^"]*\btabular-nums\b)[^"]*">23<\/dd><\/div>$/);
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
    assert.match(box('neutral')[1], /\bborder\b[^"]*\bbg-surface-raised\b/);
});

test('stat tile: rótulo e valor ≥ 4,5:1 sobre o fundo de cada tom', () => {
    for (const [tone, t] of Object.entries(statMod.STAT_TILE_TONES)) {
        const bg = pick(t.box.split(' ').find((c) => c.startsWith('bg-')));
        for (const fg of [pick(t.label), pick(t.value)]) {
            assert.ok(ratio(fg, bg) >= 4.5, `${tone}: ${fg} sobre ${bg} = ${ratio(fg, bg).toFixed(2)}:1`);
        }
    }
});

test('ui/v2 não usa Object.hasOwn (rebenta o render no iOS < 15.4); exporta o Stat Tile no index', async () => {
    const { readdirSync, readFileSync } = await import('node:fs');
    const dir = join(resolve(dirname(fileURLToPath(import.meta.url)), '..', '..'), 'resources/js/Components/ui/v2');
    for (const f of readdirSync(dir)) {
        assert.doesNotMatch(readFileSync(join(dir, f), 'utf8'), /Object\.hasOwn\s*\(/, f);
    }
    const idx = await loadModule('Components/ui/v2/index.js', { inertiaStub: 'export const Link = () => null; export const router = { on() { return () => {}; } }; export const usePage = () => ({ props: {} });' });
    assert.equal(typeof idx.StatTile, 'function');
    assert.equal(typeof idx.StatGrid, 'function');
});
