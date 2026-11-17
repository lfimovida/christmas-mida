// LF-100729 (Plataforma 2.0) — Banner, EmptyState, DetailList/DetailRow e o
// ActionButton partilhado (Components/ui/v2).
//
//   node tests/js/uiV2Feedback.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { loadModule } from './renderPage.mjs';
import { render, act } from './reactHarness.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const inertiaStub = `import React from 'react';
// forwardRef, como o <Link> verdadeiro do Inertia (o ref chega ao <a>)
export const Link = React.forwardRef(({ href, children, ...p }, ref) => React.createElement('a', { ref, href, ...p }, children));
export const router = { on() { return () => {}; } };
export const usePage = () => ({ props: {} });`;
const ui = await loadModule('Components/ui/v2/index.js', { inertiaStub });
const { semantic } = await import(pathToFileURL(join(root, 'design-tokens.js')).href);
const h = React.createElement;
const html = (el) => renderToStaticMarkup(el);
const classOf = (markup, tag) => markup.match(new RegExp(`<${tag}[^>]*class="([^"]*)"`))?.[1] ?? '';
const all = (node, type, out = []) => {
    for (const c of node.children ?? []) {
        if (c.type === type) out.push(c);
        all(c, type, out);
    }
    return out;
};

// ── ActionButton ────────────────────────────────────────────────────────────
test('ActionButton: href → <a>, onClick → <button type="button">, nenhum → nada; a classe de quem chama ganha', () => {
    assert.match(html(h(ui.ActionButton, { href: '/x', 'aria-label': 'Abrir: X' }, 'Abrir')), /^<a href="\/x" aria-label="Abrir: X" class="[^"]*rounded-full[^"]*focus-visible:ring-2/);
    assert.match(html(h(ui.ActionButton, { onClick() {} }, 'Ir')), /^<button type="button" class=/);
    assert.equal(html(h(ui.ActionButton, null, 'Nada')), '');
    const cls = classOf(html(h(ui.ActionButton, { href: '/x', className: 'bg-surface-raised' }, 'A')), 'a');
    assert.match(cls, /\bbg-surface-raised\b/);
    assert.ok(!cls.split(/\s+/).includes('bg-action-secondary'), 'tailwind-merge tira o fundo antigo');
    assert.match(cls, /hover:bg-action-secondary-hover/);
});

// ── Banner ──────────────────────────────────────────────────────────────────
// o par esperado de cada tom fica escrito aqui (não lido de BANNER_TONES): trocar
// o fundo de um tom no banner.jsx tem de pôr este teste vermelho (revisão t43)
const EXPECTED_TONES = {
    positive: { box: 'bg-surface-positive-subtle', ink: 'text-fg-positive' },
    caution: { box: 'bg-surface-caution-subtle', ink: 'text-fg-caution' },
    negative: { box: 'bg-surface-negative-subtle', ink: 'text-fg-negative' },
    info: { box: 'bg-surface-info-subtle', ink: 'text-fg-info' },
    accent: { box: 'bg-surface-accent-subtle', ink: 'text-fg-accent' },
};

test('Banner: cada tom usa fundo suave, ícone e título na cor forte; texto em fg-primary; ícone decorativo', () => {
    assert.deepEqual(Object.keys(ui.BANNER_TONES).sort(), Object.keys(EXPECTED_TONES).sort(), 'os 5 tons do Figma');
    for (const [tone, t] of Object.entries(EXPECTED_TONES)) {
        const out = html(h(ui.Banner, { tone, title: 'Consentimento em falta' }, 'O proprietário ainda não assinou.'));
        assert.match(classOf(out, 'div'), new RegExp(`\\b${t.box}\\b`), tone);
        const svg = out.match(/<svg[^>]*>/)[0];
        assert.match(svg, /aria-hidden="true"/, `${tone}: ícone decorativo`);
        assert.match(svg, new RegExp(`class="[^"]*${t.ink}`), `${tone}: ícone na cor do tom`);
        assert.match(out, new RegExp(`<p class="[^"]*${t.ink}[^"]*">Consentimento em falta</p>`), `${tone}: título`);
        assert.match(out, /<div class="[^"]*text-fg-primary[^"]*">O proprietário ainda não assinou\.<\/div>/);
        assert.match(classOf(out, 'div'), /\brounded-lg\b/);
    }
    assert.match(classOf(html(h(ui.Banner, { tone: 'inexistente', title: 'x' })), 'div'), /bg-surface-info-subtle/, 'tom desconhecido → info');
});

test('Banner: título e texto de cada tom com ≥ 4,5:1 sobre o fundo (valores do design-tokens.js)', () => {
    const lum = (hex) => {
        const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
        return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
    };
    const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
    for (const [tone, t] of Object.entries(EXPECTED_TONES)) {
        const bg = semantic.surface[t.box.replace('bg-surface-', '')];
        const ink = semantic.fg[t.ink.replace('text-fg-', '')];
        assert.ok(bg && ink, `${tone}: tokens resolvidos`);
        assert.ok(ratio(ink, bg) >= 4.5, `${tone} título: ${ink} sobre ${bg} = ${ratio(ink, bg).toFixed(2)}`);
        assert.ok(ratio(semantic.fg.primary, bg) >= 4.5, `${tone} texto`);
    }
});

test('Banner: sem role por omissão; live=polite → status, assertive → alert', () => {
    assert.doesNotMatch(html(h(ui.Banner, { title: 'x' })), /role=/);
    assert.match(html(h(ui.Banner, { title: 'x', live: 'polite' })), /^<div role="status"/);
    assert.match(html(h(ui.Banner, { title: 'x', live: 'assertive' })), /^<div role="alert"/);
    assert.doesNotMatch(html(h(ui.Banner, { title: 'x', live: 'gritar' })), /role=/);
});

test('Banner: ação à direita em cápsula branca (href ou onAction); sem destino não há botão', () => {
    const out = html(h(ui.Banner, { tone: 'caution', title: 'À espera do cliente há 7 dias', actionLabel: 'Ligar ao Rui', href: '/processos/8' }));
    assert.match(out, /<a href="\/processos\/8" class="[^"]*bg-surface-raised[^"]*">Ligar ao Rui<\/a>/);
    assert.match(html(h(ui.Banner, { title: 't', actionLabel: 'Tentar outra vez', onAction() {}, actionAriaLabel: 'Tentar outra vez o envio' })), /<button type="button" aria-label="Tentar outra vez o envio"/);
    assert.doesNotMatch(html(h(ui.Banner, { title: 't', actionLabel: 'Sem destino' })), /<a |<button/);
});

test('Banner montado: onAction é chamado ao clicar', () => {
    let n = 0;
    const r = render(h(ui.Banner, { title: 't', actionLabel: 'Ir', onAction: () => n++ }));
    act(() => all(r, 'button')[0].props.onClick());
    assert.equal(n, 1);
    r.unmount();
});

// ── EmptyState ──────────────────────────────────────────────────────────────
test('EmptyState: ícone decorativo num círculo, título, explicação e «Limpar filtros»', () => {
    const out = html(h(ui.EmptyState, { title: 'Sem resultados para «Tavares»', actionLabel: 'Limpar filtros', onAction() {} }, 'Confirme o NIF ou o telemóvel, ou limpe os filtros.'));
    assert.match(out, /<span class="[^"]*rounded-full bg-surface-muted"><svg[^>]*aria-hidden="true"[^>]*>/);
    assert.match(out, /<p class="[^"]*font-semibold[^"]*">Sem resultados para «Tavares»<\/p>/);
    assert.match(out, /<div class="[^"]*text-fg-secondary[^"]*">Confirme o NIF/);
    assert.match(out, /<button type="button" class="[^"]*mt-4[^"]*">Limpar filtros<\/button>/);
    assert.doesNotMatch(out, /role=/);
});

test('EmptyState: headingLevel dá um título de verdade (2–6); icon={null} tira o ícone; sem ação não há botão', () => {
    assert.match(html(h(ui.EmptyState, { title: 'Nada', headingLevel: 3 })), /<h3 class=/);
    assert.match(html(h(ui.EmptyState, { title: 'Nada', headingLevel: 1 })), /<h2 class=/, 'h1 é da página');
    assert.doesNotMatch(html(h(ui.EmptyState, { title: 'Nada', icon: null })), /<svg/);
    assert.doesNotMatch(html(h(ui.EmptyState, { title: 'Nada' })), /<a |<button/);
});

test('DataTable vazia com um <EmptyState>: role=status à volta, sem a folga da frase simples', () => {
    const out = html(h(ui.DataTable, { columns: [{ key: 'n', header: 'Nome' }], rows: [], empty: h(ui.EmptyState, { title: 'Sem leads' }) }));
    assert.match(out, /^<div role="status"><div class="[^"]*py-10/);
    // o embrulho não tem classe nenhuma (nem class=""): a folga é só a do EmptyState
    assert.equal(out.match(/py-10/g).length, 1);
    assert.match(html(h(ui.DataTable, { columns: [], rows: [], empty: 'Nada.' })), /^<div class="px-4 py-10[^"]*" role="status">Nada\.<\/div>/);
});

// ── DetailList / DetailRow ──────────────────────────────────────────────────
test('DetailRow: <dl> com <div><dt><dd>, rótulo secundário, valor escuro à direita', () => {
    const out = html(h(ui.DetailList, null, h(ui.DetailRow, { label: 'Telemóvel', value: '936 112 004' }), h(ui.DetailRow, { label: 'Produto', value: 'Seguro de vida' })));
    assert.match(out, /^<dl class="[^"]*divide-y divide-line-subtle[^"]*"><div class="[^"]*"><dt class="[^"]*text-fg-secondary[^"]*">Telemóvel<\/dt><dd class="[^"]*text-right[^"]*text-fg-primary[^"]*">936 112 004<\/dd><\/div>/);
    assert.equal(out.match(/<dt/g).length, 2);
});

test('DetailRow: vazio → «—» em fg-secondary; 0 é um valor; children ganham a value; numeric', () => {
    for (const v of [null, undefined, '', false]) {
        assert.match(html(h(ui.DetailRow, { label: 'Origem', value: v })), /<dd class="[^"]*text-fg-secondary[^"]*">—<\/dd>/, String(v));
    }
    assert.match(html(h(ui.DetailRow, { label: 'Filhos', value: 0 })), /<dd class="[^"]*text-fg-primary[^"]*">0<\/dd>/);
    assert.match(html(h(ui.DetailRow, { label: 'Estado', value: 'x' }, h('b', null, 'Em contacto'))), /<dd[^>]*><b>Em contacto<\/b><\/dd>/);
    assert.match(classOf(html(h(ui.DetailRow, { label: 'TAN', value: '3,10%', numeric: true })), 'dd'), /tabular-nums/);
    assert.doesNotMatch(classOf(html(h(ui.DetailRow, { label: 'TAN', value: '3,10%' })), 'dd'), /tabular-nums/);
});

// ── ActionRow continua igual depois de passar para o ActionButton ────────────
test('ActionRow (refeito sobre ActionButton): mesmo nome acessível e mesma cápsula', () => {
    const out = html(h(ui.ActionRow, { title: 'Nuno Batista', actionLabel: 'Apanhar', href: '/leads/1' }));
    assert.match(out, /<a href="\/leads\/1" aria-label="Apanhar: Nuno Batista" class="[^"]*bg-action-secondary/);
    assert.match(html(h(ui.ActionRow, { title: 'C', actionLabel: 'Preencher', onAction() {} })), /<button type="button" aria-label="Preencher: C"/);
    assert.doesNotMatch(html(h(ui.ActionRow, { title: 'C', actionLabel: 'Abrir' })), /<a |<button/);
});

// ── Revisão adversarial (LOW) ───────────────────────────────────────────────
test('revisão: Banner com icon={null} ou {false} não tem ícone (como o EmptyState) e não rebenta', () => {
    assert.doesNotMatch(html(h(ui.Banner, { title: 't', icon: null })), /<svg/);
    assert.doesNotMatch(html(h(ui.Banner, { title: 't', icon: false })), /<svg/);
    assert.match(html(h(ui.Banner, { title: 't' })), /<svg/);
});

test('revisão: ActionButton passa o ref e não perde o onClick num link', () => {
    let got = null;
    let clicked = 0;
    const r = render(h(ui.ActionButton, { href: '/x', onClick: () => clicked++, ref: (n) => { got = n; } }, 'Abrir'));
    const a = all(r, 'a')[0];
    assert.equal(got, a, 'o ref chega ao elemento');
    act(() => a.props.onClick());
    assert.equal(clicked, 1);
    r.unmount();
});

test('revisão: rótulo longo fica com metade da linha no máximo (o valor não encolhe até uma letra)', () => {
    assert.match(html(h(ui.DetailRow, { label: 'Diretor de Distrito Júnior responsável', value: 'Tomás Pereira' })), /<dt class="max-w-\[50%\][^"]*break-words/);
});

// ── extras trazidos do #1070 (LF-100766), que fecha a favor desta cadeia ──
test('Banner: tom que não é seu («constructor», «toString», «__proto__») cai em info e não rebenta', () => {
    const info = classOf(html(h(ui.Banner, { tone: 'info', title: 'T' })), 'div');
    for (const tone of ['constructor', 'toString', '__proto__', 'hasOwnProperty']) {
        const cls = classOf(html(h(ui.Banner, { tone, title: 'T' })), 'div');
        assert.equal(cls, info, tone);
    }
});

test('Banner vazio: só a região viva fica no DOM (sem caixa nem ícone), para o texto de depois ser anunciado', () => {
    const empty = html(h(ui.Banner, { live: 'polite', tone: 'negative' }));
    assert.equal(empty, '<div role="status" data-empty=""></div>');
    for (const blank of [null, false, '']) {
        assert.match(html(h(ui.Banner, { live: 'assertive', title: blank }, blank)), /^<div role="alert" data-empty=""><\/div>$/);
    }
    // com ação, mesmo sem texto, continua a ser um aviso desenhado
    assert.match(html(h(ui.Banner, { actionLabel: 'Ligar', href: '/x' })), /bg-surface-info-subtle/);
});

test('DetailRow: NaN é vazio («—» em fg-secondary), 0 continua a ser um valor', () => {
    const nan = html(h(ui.DetailList, null, h(ui.DetailRow, { label: 'Taxa', value: NaN })));
    assert.match(nan, /<dd class="[^"]*text-fg-secondary[^"]*">—<\/dd>/);
    assert.match(html(h(ui.DetailList, null, h(ui.DetailRow, { label: 'Taxa', value: 0 }))), /text-fg-primary[^"]*">0<\/dd>/);
});

test('ui/v2 não usa Object.hasOwn (rebenta o render no iOS < 15.4)', async () => {
    const { readdirSync, readFileSync } = await import('node:fs');
    const dir = join(root, 'resources/js/Components/ui/v2');
    for (const f of readdirSync(dir)) assert.doesNotMatch(readFileSync(join(dir, f), 'utf8'), /Object\.hasOwn\s*\(/, f);
});
