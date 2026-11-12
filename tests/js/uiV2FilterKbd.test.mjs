// LF-100773 — Filter Chip e Kbd do kit 2.0 (Figma «Design System · Componentes»,
// Ações e campos 703-1118). Ainda sem ecrãs a usá-los: o teste prova as regras
// no HTML; o menu aberto (portal) é verificado no Chrome (harness).
//
//   node --test tests/js/uiV2FilterKbd.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule } from './renderPage.mjs';

const chipMod = await loadModule('Components/ui/v2/filter-chip.jsx');
const kbdMod = await loadModule('Components/ui/v2/kbd.jsx');
const FilterChip = chipMod.default;
const { filterState, filterOptions, menuKeyIndex } = chipMod;
const Kbd = kbdMod.default;
const { kbdKeys } = kbdMod;
const h = React.createElement;
const html = (C, p) => renderToStaticMarkup(h(C, p));

const { semantic } = await import(resolve(dirname(fileURLToPath(import.meta.url)), '..', '..', 'design-tokens.js'));
const rgb = (hex) => hex.slice(1, 7).match(/\w\w/g).map((x) => parseInt(x, 16));
const blend = (fg, bg) => { const a = fg.length > 7 ? parseInt(fg.slice(7, 9), 16) / 255 : 1; const f = rgb(fg), b = rgb(bg); return '#' + f.map((c, i) => Math.round(c * a + b[i] * (1 - a)).toString(16).padStart(2, '0')).join(''); };
const lum = (hex) => rgb(hex).map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)).reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0);
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

const PRODUTOS = [
    { value: 'all', label: 'Todos' },
    { value: 'ch', label: 'Crédito habitação' },
    { value: 'vida', label: 'Seguro de vida' },
];

// ---------------------------------------------------------------- Filter Chip
test('filter chip: mostra sempre «Rótulo: valor»; sem filtro = Default (claro)', () => {
    const out = html(FilterChip, { label: 'Produto', value: 'all', options: PRODUTOS });
    assert.match(out, /^<button type="button" data-filter-chip="default" class="[^"]*" aria-haspopup="dialog" aria-expanded="false"/);
    assert.match(out, /data-filter-chip="default"/);
    assert.match(out, />Produto: <span>Todos<\/span><\/span>/);
    assert.match(out, /border-line bg-surface-raised text-fg-primary/);
    assert.doesNotMatch(out, /bg-action-selected/);
});

test('filter chip: valor aplicado = Active (cápsula escura, valor a negrito)', () => {
    const out = html(FilterChip, { label: 'Produto', value: 'ch', options: PRODUTOS });
    assert.match(out, /data-filter-chip="active"/);
    assert.match(out, /border-action-selected bg-action-selected text-fg-inverse/);
    assert.match(out, />Produto: <span class="font-semibold">Crédito habitação<\/span>/);
    assert.ok(ratio(semantic.fg.inverse, semantic.action.selected) >= 4.5);
    assert.ok(ratio(semantic.fg.primary, semantic.surface.raised) >= 4.5);
});

test('filter chip: allValue define o «sem filtro»; valor desconhecido cai no allValue', () => {
    let s = filterState({ value: 'ch', options: PRODUTOS, allValue: 'ch' });
    assert.equal(s.active, false);
    s = filterState({ value: 'nope', options: PRODUTOS });
    assert.equal(s.current.label, 'Todos');
    assert.equal(s.active, false);
    s = filterState({ value: 0, options: [{ value: null, label: 'x' }, { value: 0, label: 'Zero' }, { value: 1, label: 'Um' }], allValue: 1 });
    assert.equal(s.current.label, 'Zero');
    assert.equal(s.active, true, 'valor 0 não é tratado como vazio');
    assert.deepEqual(filterOptions(null), []);
    assert.match(html(FilterChip, { label: 'Produto', options: [] }), /Produto: <span>—<\/span>/);
});

test('filter chip: alvo de toque ≥ 32 px, foco visível só por teclado, nome comprido corta sem rebentar', () => {
    const out = html(FilterChip, { label: 'Responsável', value: 'all', options: PRODUTOS, className: 'w-40' });
    assert.match(out, /min-h-9/);
    assert.match(out, /focus-visible:ring-2 focus-visible:ring-line-focus/);
    assert.match(out, /max-w-full[^"]*w-40/);
    assert.match(out, /<span class="truncate">/);
    assert.match(out, /<svg[^>]*class="lucide lucide-chevron-down size-4 shrink-0[^"]*" aria-hidden="true">/);
});

test('filter chip: teclas do menu — ↓/↑ dão a volta, Home/End, o resto não faz nada', () => {
    assert.equal(menuKeyIndex('ArrowDown', 2, 3), 0);
    assert.equal(menuKeyIndex('ArrowUp', 0, 3), 2);
    assert.equal(menuKeyIndex('Home', 2, 3), 0);
    assert.equal(menuKeyIndex('End', 0, 3), 2);
    assert.equal(menuKeyIndex('Tab', 0, 3), null);
    assert.equal(menuKeyIndex('ArrowDown', 0, 0), null);
});

// ---------------------------------------------------------------- Kbd
test('kbd: <kbd> escondido no telemóvel e do leitor de ecrã', () => {
    const out = html(Kbd, { keys: '⌘K' });
    assert.match(out, /^<kbd aria-hidden="true" data-kbd="light" class="hidden [^"]*sm:inline-flex/);
    assert.match(out, />⌘K<\/kbd>$/);
    assert.match(out, /border-line bg-surface-raised text-fg-secondary/);
    assert.ok(ratio(semantic.fg.secondary, semantic.surface.raised) >= 4.5);
});

test('kbd: combinação = um <kbd> por tecla dentro de outro; superfície da banda', () => {
    const out = html(Kbd, { keys: ['Ctrl', 'K'], surface: 'band' });
    assert.match(out, /data-kbd="band"/);
    assert.match(out, /border-line-on-band bg-surface-on-band text-fg-on-band/);
    assert.match(out, /<kbd class="font-sans">Ctrl<\/kbd><kbd class="font-sans">K<\/kbd><\/kbd>$/);
    // texto da banda sobre o fundo translúcido da banda
    const bg = blend(semantic.surface['on-band'], semantic.surface.band);
    assert.ok(ratio(semantic.fg['on-band'], bg) >= 4.5);
});

test('kbd: superfície desconhecida = light; sem teclas não desenha nada', () => {
    assert.match(html(Kbd, { keys: 'Esc', surface: 'x' }), /data-kbd="light"[^>]*border-line bg-surface-raised/);
    assert.equal(html(Kbd, { keys: '' }), '');
    assert.equal(html(Kbd, { keys: [null, ' '] }), '');
    assert.deepEqual(kbdKeys(['/', 0, undefined]), ['/', '0']);
});
