// LF-100757 — Count Badge e Segmented Control do kit 2.0 (Figma «Design
// System · Componentes», Ações e campos). Ainda sem ecrãs a usá-los: o teste
// prova as regras do Figma no HTML e o comportamento num render real.
//
//   node --test tests/js/uiV2CountBadgeSegmented.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule } from './renderPage.mjs';
import { render, act } from './reactHarness.mjs';

const badge = await loadModule('Components/ui/v2/count-badge.jsx');
const seg = await loadModule('Components/ui/v2/segmented-control.jsx');
const CountBadge = badge.default;
const SegmentedControl = seg.default;
const html = (C, p) => renderToStaticMarkup(React.createElement(C, p));

// ------------------------------------------------------------- Count Badge
test('count badge: 0, negativos e lixo não desenham nada (Figma: «esconde o contador»)', () => {
    for (const count of [0, -3, null, undefined, '', 'abc', NaN, 0.4]) {
        assert.equal(html(CountBadge, { count }), '', String(count));
    }
    assert.match(html(CountBadge, { count: 12 }), />12</, 'âncora: um número positivo desenha');
});

test('count badge: acima de 99 lê «99+»; o max é configurável', () => {
    assert.match(html(CountBadge, { count: 99 }), />99</);
    assert.match(html(CountBadge, { count: 140 }), />99\+</);
    assert.match(html(CountBadge, { count: 12, max: 9 }), />9\+</);
    assert.match(html(CountBadge, { count: '7' }), />7</);
});

test('count badge: os 4 tons do Figma têm classes próprias; um tom desconhecido cai no neutro', () => {
    const cls = (tone) => html(CountBadge, { count: 3, tone }).match(/class="([^"]*)"/)[1];
    const tones = badge.COUNT_BADGE_TONES;
    assert.deepEqual(tones, ['neutral', 'accent', 'inverse', 'onBand']);
    assert.equal(new Set(tones.map(cls)).size, 4, 'cada tom é diferente');
    assert.match(cls('accent'), /\bbg-surface-accent\b/);
    assert.match(cls('accent'), /\btext-fg-on-accent\b/, 'texto sobre o dourado: o escuro, nunca branco');
    assert.equal(cls('xpto'), cls('neutral'));
});

test('count badge: srLabel dá significado ao número para leitores de ecrã', () => {
    assert.match(html(CountBadge, { count: 2, srLabel: 'leads novas' }), /2<span class="sr-only"> leads novas<\/span>/);
});

// ------------------------------------------------------- Segmented Control
const OPTS = [
    { value: 'all', label: 'Todas', count: 9 },
    { value: 'new', label: 'Novas', count: 2 },
    { value: 'contact', label: 'Em contacto', count: 0 },
    { value: 'proposal', label: 'Com proposta' },
];

test('segmented: radiogroup com um único radio marcado e uma só paragem de Tab', () => {
    const h = html(SegmentedControl, { options: OPTS, value: 'new', label: 'Estado da lead' });
    assert.match(h, /role="radiogroup" aria-label="Estado da lead"/);
    const radios = [...h.matchAll(/<button[^>]*role="radio"[^>]*>/g)].map((m) => m[0]);
    assert.equal(radios.length, 4);
    assert.deepEqual(radios.map((r) => /aria-checked="true"/.test(r)), [false, true, false, false]);
    assert.deepEqual(radios.map((r) => r.match(/tabindex="(-?\d)"/)[1]), ['-1', '0', '-1', '-1']);
});

test('segmented: o contador aparece quando existe (0 incluído: num filtro, «0» é informação); sem count, não há número', () => {
    const h = html(SegmentedControl, { options: OPTS, value: 'all' });
    assert.match(h, /Todas<span[^>]*>9<\/span>/);
    assert.match(h, /Em contacto<span[^>]*>0<\/span>/);
    assert.match(h, /Com proposta<\/button>/);
});

test('segmented: valor do URL em texto («3») ainda seleciona a opção 3', () => {
    const h = html(SegmentedControl, { options: [{ value: 1, label: 'Um' }, { value: 3, label: 'Três' }], value: '3' });
    const radios = [...h.matchAll(/<button[^>]*role="radio"[^>]*>/g)].map((m) => /aria-checked="true"/.test(m[0]));
    assert.deepEqual(radios, [false, true]);
});

test('segmented: tamanhos M (36 px) e S (32 px: nunca abaixo do alvo de toque)', () => {
    const btn = (size) => html(SegmentedControl, { options: OPTS, value: 'all', size }).match(/<button[^>]*class="([^"]*)"/)[1];
    assert.match(btn('M'), /\bmin-h-9\b/);
    assert.match(btn('S'), /\bmin-h-8\b/);
    assert.equal(btn('XL'), btn('M'), 'tamanho desconhecido = M');
});

test('segmented: o selecionado é a cápsula escura (nunca o dourado da ação principal)', () => {
    const h = html(SegmentedControl, { options: OPTS, value: 'new' });
    const sel = h.match(/<button[^>]*aria-checked="true"[^>]*class="([^"]*)"/)[1];
    assert.match(sel, /\bbg-action-selected\b/);
    assert.doesNotMatch(h, /bg-(surface-)?accent\b|bg-action-primary/);
});

test('segmented: teclas — setas andam e dão a volta, Home/End vão aos extremos, o resto não faz nada', () => {
    const n = seg.nextSegmentIndex;
    assert.equal(n(0, 'ArrowRight', 4), 1);
    assert.equal(n(3, 'ArrowRight', 4), 0);
    assert.equal(n(0, 'ArrowLeft', 4), 3);
    assert.equal(n(2, 'ArrowDown', 4), 3);
    assert.equal(n(2, 'ArrowUp', 4), 1);
    assert.equal(n(2, 'Home', 4), 0);
    assert.equal(n(1, 'End', 4), 3);
    assert.equal(n(1, 'a', 4), null);
    assert.equal(n(-1, 'ArrowRight', 4), 1, 'nada selecionado: parte do primeiro');
    assert.equal(n(0, 'ArrowRight', 0), null);
});

test('segmented (render real): clicar e usar setas muda a seleção pelo onChange, uma de cada vez', () => {
    const picks = [];
    let setValue;
    function Host() {
        const [value, set] = React.useState('all');
        setValue = set;
        return React.createElement(SegmentedControl, { options: OPTS, value, onChange: (v) => { picks.push(v); set(v); } });
    }
    const tree = render(React.createElement(Host));
    const find = (pred) => { const out = []; const walk = (x) => { for (const c of x.children ?? []) { if (pred(c)) out.push(c); walk(c); } }; walk(tree); return out; };
    const group = () => find((x) => x.props?.role === 'radiogroup')[0];
    const checked = () => find((x) => x.props?.role === 'radio').map((b) => b.props['aria-checked']);
    const key = (k) => { let prevented = false; act(() => group().props.onKeyDown({ key: k, preventDefault() { prevented = true; } })); return prevented; };

    assert.deepEqual(checked(), [true, false, false, false]);
    act(() => find((x) => x.props?.role === 'radio')[2].props.onClick());
    assert.deepEqual(checked(), [false, false, true, false]);
    assert.equal(key('ArrowRight'), true);
    assert.deepEqual(checked(), [false, false, false, true]);
    key('ArrowRight'); // volta ao início
    assert.deepEqual(checked(), [true, false, false, false]);
    assert.equal(key('x'), false, 'outras teclas passam (não roubam o Tab nem a escrita)');
    // clicar no que já está selecionado não volta a disparar onChange
    act(() => find((x) => x.props?.role === 'radio')[0].props.onClick());
    assert.deepEqual(picks, ['contact', 'proposal', 'all']);
    tree.unmount();
    void setValue;
});
