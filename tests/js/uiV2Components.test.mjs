// LF-1682 (Plataforma 2.0, A3) — os componentes base 2.0 (Components/ui/v2):
// Card, KpiTile, ActionRow, StatusPill, WithAside. Um teste por variante, o
// foco visível do Design System e o contraste dos tons da pastilha.
//
//   node tests/js/uiV2Components.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { loadModule } from './renderPage.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
// O <Link> do Inertia como um <a> (o stub por omissão só devolve os filhos).
const inertiaStub = `import React from 'react';
export const Link = ({ href, children, ...p }) => React.createElement('a', { href, ...p }, children);
export const router = { on() { return () => {}; } };
export const usePage = () => ({ props: {} });`;
const ui = await loadModule('Components/ui/v2/index.js', { inertiaStub });
const { semantic } = await import(pathToFileURL(join(root, 'design-tokens.js')).href);
const h = React.createElement;
const html = (el) => renderToStaticMarkup(el);
const classOf = (markup, tag) => markup.match(new RegExp(`<${tag}[^>]*class="([^"]*)"`))?.[1] ?? '';

// ── Card ────────────────────────────────────────────────────────────────────
test('Card: secção com raio 16 px, título ligado por aria-labelledby, subtítulo e lado direito', () => {
    const out = html(h(ui.Card, { title: 'Precisa de ti', subtitle: 'O resto está com o cliente.', aside: '4' }, 'corpo'));
    assert.match(out, /^<section/);
    assert.match(classOf(out, 'section'), /\brounded-2xl\b/);
    assert.match(classOf(out, 'section'), /\bbg-surface-raised\b/);
    const id = out.match(/<h2 id="([^"]+)"/)?.[1];
    assert.ok(id, 'o título é um <h2> com id');
    assert.match(out, new RegExp(`aria-labelledby="${id.replace(/[:]/g, '\\:')}"`));
    assert.match(out, />O resto está com o cliente\.</);
    assert.match(out, />4</);
    assert.match(out, />corpo</);
});

test('Card: sem título não há cabeçalho nem aria-labelledby; headingLevel muda o nível', () => {
    const plain = html(h(ui.Card, null, 'só corpo'));
    assert.doesNotMatch(plain, /<header|aria-labelledby/);
    assert.match(html(h(ui.Card, { title: 'T', headingLevel: 3 })), /<h3 /);
    assert.match(html(h(ui.Card, { title: 'T', headingLevel: 1 })), /<h2 /, 'h1 é da página, nunca de um cartão');
    const div = html(h(ui.Card, { as: 'div', title: 'T' }));
    assert.match(div, /^<div/);
    assert.doesNotMatch(div, /aria-labelledby/, 'num <div> o nome não conta');
    assert.match(html(h(ui.Card, { aside: 0 })), /<header[^>]*>.*>0</, 'uma contagem 0 aparece');
});

// ── KpiTile ─────────────────────────────────────────────────────────────────
test('KpiTile: rótulo, valor, nota; variação a subir verde com a palavra para o leitor de ecrã', () => {
    const out = html(h(ui.KpiTile, { label: 'Prémios de seguros · este mês', value: '760 €', note: 'Compromisso: 1 000 €', delta: { direction: 'up', value: '12%' }, trend: [1, 3, 2, 5] }));
    assert.match(out, />Prémios de seguros · este mês</);
    assert.match(out, />760 €</);
    assert.match(out, /Compromisso: 1 000 €/);
    assert.match(out, /class="[^"]*text-fg-positive[^"]*"/);
    assert.match(out, /<span class="sr-only">subiu <\/span>12%/);
    assert.match(out, /<span aria-hidden="true">▲ <\/span>/, 'a seta é decorativa');
    assert.match(out, /<svg aria-hidden="true"[^>]*>.*stroke-status-positive/);
});

test('KpiTile: a descer fica vermelho; sem tendência (ou com um só ponto) não há linha', () => {
    const down = html(h(ui.KpiTile, { label: 'L', value: '1', delta: { direction: 'down', value: '3' }, trend: [5, 4, 1] }));
    assert.match(down, /text-fg-negative/);
    assert.match(down, /stroke-status-negative/);
    assert.match(down, /<span class="sr-only">desceu <\/span>/);
    assert.doesNotMatch(html(h(ui.KpiTile, { label: 'L', value: '1' })), /<svg/);
    assert.doesNotMatch(html(h(ui.KpiTile, { label: 'L', value: '1', trend: [7] })), /<svg/);
    assert.doesNotMatch(html(h(ui.KpiTile, { label: 'L', value: '1', delta: { direction: 'sideways', value: 'x' } })), /sr-only/);
    const late = html(h(ui.KpiTile, { label: 'Processos em atraso', value: '9', delta: { direction: 'up', value: '3', tone: 'negative' }, trend: [1, 2, 3] }));
    assert.match(late, /text-fg-negative/);
    assert.match(late, /stroke-status-negative/);
    assert.doesNotMatch(late, /fg-positive|status-positive/);
    assert.match(html(h(ui.KpiTile, { label: 'L', value: '1', trend: [3, 1] })), /stroke-status-neutral/, 'sem variação, a linha é neutra');
});

test('sparklinePoints: escala ao rectângulo, y invertido, valores iguais não dividem por zero', () => {
    assert.equal(ui.sparklinePoints([0, 10], 64, 24), '0,22 64,2');
    assert.equal(ui.sparklinePoints([5, 5, 5], 64, 24), '0,22 32,22 64,22');
    assert.equal(ui.sparklinePoints(['a', null]), null);
    assert.equal(ui.sparklinePoints([0, null, '', 10], 64, 24), '0,22 64,2', 'sem dado não é zero');
    assert.equal(ui.sparklinePoints(undefined), null);
});

// ── ActionRow ───────────────────────────────────────────────────────────────
test('ActionRow com href: <li> com um <a> cujo nome diz a ação E a coisa, e foco visível', () => {
    const out = html(h(ui.ActionRow, { title: 'Nuno Batista · lead nova no centro', description: 'Seguro de vida · há 20 h', actionLabel: 'Apanhar', href: '/leads/1' }));
    assert.match(out, /^<li/);
    assert.match(out, /<a href="\/leads\/1" aria-label="Apanhar: Nuno Batista · lead nova no centro"/);
    const cls = classOf(out, 'a');
    for (const c of ['focus-visible:ring-2', 'focus-visible:ring-fg-primary', 'focus-visible:ring-offset-2', 'rounded-full', 'bg-action-secondary']) {
        assert.ok(cls.split(/\s+/).includes(c), `falta ${c} no botão`);
    }
    assert.match(out, />Seguro de vida · há 20 h</);
});

test('ActionRow com onAction: <button type="button">; sem href nem onAction não há botão', () => {
    const out = html(h(ui.ActionRow, { title: 'Compromisso de novembro', actionLabel: 'Preencher', onAction() {} }));
    assert.match(out, /<button type="button" aria-label="Preencher: Compromisso de novembro"/);
    const jsx = html(h(ui.ActionRow, { title: h('b', null, 'Ana'), actionLabel: 'Abrir', href: '/x' }));
    assert.doesNotMatch(jsx, /aria-label/, 'sem texto para compor, fica o nome visível');
    assert.doesNotMatch(jsx, /object Object/);
    assert.match(html(h(ui.ActionRow, { title: h('b', null, 'Ana'), actionLabel: 'Abrir', actionAriaLabel: 'Abrir: Ana', href: '/x' })), /aria-label="Abrir: Ana"/);
    const info = html(h(ui.ActionRow, { title: 'Só informação', actionLabel: 'Abrir' }));
    assert.doesNotMatch(info, /<a |<button/);
});

// ── StatusPill ──────────────────────────────────────────────────────────────
test('StatusPill: cada tom usa o fundo suave e o texto do seu estado; ponto opcional decorativo', () => {
    for (const tone of Object.keys(ui.PILL_TONES)) {
        const out = html(h(ui.StatusPill, { tone, dot: true }, 'Cliente'));
        for (const c of ui.PILL_TONES[tone].pill.split(' ')) assert.match(out, new RegExp(`\\b${c}\\b`), `${tone}: ${c}`);
        assert.match(out, new RegExp(`<span aria-hidden="true" class="[^"]*${ui.PILL_TONES[tone].dot}`));
        assert.match(out, /rounded-full/);
    }
    assert.doesNotMatch(html(h(ui.StatusPill, null, 'x')), /aria-hidden/);
    assert.match(html(h(ui.StatusPill, { tone: 'inexistente' }, 'x')), /bg-surface-muted/, 'tom desconhecido → neutro');
});

test('StatusPill: o texto de cada tom tem ≥ 4,5:1 sobre o seu fundo (valores do design-tokens.js)', () => {
    const lum = (hex) => {
        const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
        return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
    };
    const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
    const token = (cls, prefix, group) => {
        const name = cls.split(' ').find((c) => c.startsWith(prefix)).slice(prefix.length + group.length + 1);
        return semantic[group][name || 'DEFAULT'];
    };
    for (const [tone, { pill }] of Object.entries(ui.PILL_TONES)) {
        const fg = token(pill, 'text-', 'fg');
        const bg = token(pill, 'bg-', 'surface');
        assert.ok(fg && bg, `${tone}: tokens resolvidos`);
        assert.ok(ratio(fg, bg) >= 4.5, `${tone}: ${fg} sobre ${bg} = ${ratio(fg, bg).toFixed(2)}`);
    }
});

// ── WithAside ───────────────────────────────────────────────────────────────
test('WithAside: coluna de 360 px a partir de lg, principal primeiro no HTML, <aside> com nome', () => {
    const out = html(h(ui.WithAside, { aside: h('p', null, 'lado'), asideLabel: 'Mida e agenda' }, h('p', null, 'principal')));
    assert.match(classOf(out, 'div'), /lg:grid-cols-\[minmax\(0,1fr\)_360px\]/);
    assert.match(classOf(out, 'div'), /\bgrid-cols-1\b/, 'no telemóvel, uma coluna (lateral por baixo)');
    assert.ok(out.indexOf('principal') < out.indexOf('lado'), 'a ordem do HTML é a da leitura');
    assert.match(out, /<aside aria-label="Mida e agenda"/);
    assert.doesNotMatch(html(h(ui.WithAside, null, 'só principal')), /<aside/);
});

test('WithAside: sem aside não reserva a coluna de 360 px (a principal ocupa a largura toda)', () => {
    for (const aside of [undefined, null, false, '']) {
        const out = html(h(ui.WithAside, { aside }, h('p', null, 'só principal')));
        assert.doesNotMatch(out, /360px|lg:grid-cols/, `aside=${JSON.stringify(aside)}: sem coluna vazia à direita`);
        assert.doesNotMatch(out, /<aside/);
        assert.match(classOf(out, 'div'), /\bgrid-cols-1\b/);
    }
    assert.match(classOf(html(h(ui.WithAside, { aside: 0 }, 'x')), 'div'), /_360px/, 'um 0 é conteúdo e mantém a coluna');
});
