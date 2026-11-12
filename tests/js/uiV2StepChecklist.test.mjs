// LF-100772 — Step track e Checklist Item do kit 2.0 (Figma «Design System ·
// Componentes», Dados 703-5345 «Checklist Item»; o step track vem dos ecrãs
// P2/P4/fecho do mês). Ainda sem ecrãs a usá-los: o teste prova as regras no HTML.
//
//   node --test tests/js/uiV2StepChecklist.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule } from './renderPage.mjs';

const stepMod = await loadModule('Components/ui/v2/step-track.jsx');
const listMod = await loadModule('Components/ui/v2/checklist.jsx');
const StepTrack = stepMod.default;
const { stepState, normaliseCurrent, normaliseSteps } = stepMod;
const Checklist = listMod.default;
const { ChecklistItem, checklistCount } = listMod;
const h = React.createElement;
const html = (C, p, ...c) => renderToStaticMarkup(h(C, p, ...c));

const { semantic } = await import(resolve(dirname(fileURLToPath(import.meta.url)), '..', '..', 'design-tokens.js'));
const lum = (hex) => {
    const [r, g, b] = hex.slice(1, 7).match(/\w\w/g).map((x) => parseInt(x, 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

const FIVE = ['Cliente', 'Cartão de Cidadão', 'Seguro', 'Documentos', 'Enviar'];
const states = (out) => [...out.matchAll(/data-step="(\w+)"/g)].map((m) => m[1]);

// ---------------------------------------------------------------- Step track
test('step track: <ol> com nome, um <li> por passo, antes = feito, atual, depois = por fazer', () => {
    const out = html(StepTrack, { steps: FIVE, current: 2, label: 'Proposta de seguro' });
    assert.match(out, /<ol aria-label="Proposta de seguro"/);
    assert.equal(out.match(/<li /g).length, 5);
    assert.deepEqual(states(out), ['done', 'done', 'current', 'upcoming', 'upcoming']);
    assert.equal(out.match(/aria-current="step"/g).length, 1);
    assert.match(out, /data-step="current" aria-current="step"/);
});

test('step track: o estado também é dito por escrito (não só cor/visto)', () => {
    const out = html(StepTrack, { steps: FIVE, current: 2 });
    assert.equal(out.match(/<span class="sr-only">, concluído<\/span>/g).length, 2);
    // o passo atual é dito pelo aria-current; texto escrito faria o leitor dizê-lo duas vezes
    assert.doesNotMatch(out, /passo atual/);
    // círculos e linhas escondidos do leitor de ecrã
    assert.equal(out.match(/<span aria-hidden="true" class="flex size-7/g).length, 5);
    assert.equal(out.match(/data-step-line=""/g).length, 4, 'uma linha entre cada par, nenhuma depois do último');
});

test('step track: cores — feito escuro com visto, atual dourado com número, por fazer contornado', () => {
    const out = html(StepTrack, { steps: FIVE, current: 1 });
    const dots = [...out.matchAll(/class="flex size-7[^"]*"[^>]*>(.*?)<\/span>/g)];
    assert.match(dots[0][0], /bg-action-selected text-fg-inverse/);
    assert.match(dots[0][1], /<svg/);
    assert.match(dots[1][0], /bg-action-primary text-fg-on-accent/);
    assert.equal(dots[1][1], '2');
    assert.match(dots[2][0], /border-line-strong bg-surface-raised text-fg-secondary/);
    assert.equal(dots[2][1], '3');
    // linha já percorrida escura, o resto clara
    const lines = [...out.matchAll(/data-step-line="" class="([^"]*)"/g)].map((m) => m[1]);
    assert.match(lines[0], /bg-action-selected/);
    assert.match(lines[1], /\bbg-line\b/);
});

test('step track: contraste ≥ 4.5:1 nos números e nomes', () => {
    const s = semantic;
    assert.ok(ratio(s.fg.inverse, s.action.selected) >= 4.5);
    assert.ok(ratio(s.fg['on-accent'], s.action.primary) >= 4.5);
    assert.ok(ratio(s.fg.secondary, s.surface.raised) >= 4.5);
    assert.ok(ratio(s.fg.secondary, s.surface.DEFAULT) >= 4.5);
});

test('step track: telemóvel — nomes escondidos, uma linha «Passo N de T · nome»; desktop mostra os nomes', () => {
    const out = html(StepTrack, { steps: FIVE, current: 1 });
    assert.match(out, /sr-only sm:not-sr-only/);
    assert.match(out, /<p aria-hidden="true" class="[^"]*sm:hidden">Passo 2 de 5 · <span class="font-semibold text-fg-primary">Cartão de Cidadão<\/span><\/p>/);
    const done = html(StepTrack, { steps: FIVE, current: 5 });
    assert.deepEqual(states(done), ['done', 'done', 'done', 'done', 'done']);
    assert.doesNotMatch(done, /aria-current/);
    assert.match(done, /Concluído · 5 de 5/);
});

test('step track: vertical — nomes sempre visíveis, sem a linha de telemóvel', () => {
    const out = html(StepTrack, { steps: FIVE, current: 0, orientation: 'vertical' });
    assert.match(out, /data-step-track="vertical"/);
    assert.match(out, /<ol aria-label="Passos" class="flex flex-col">/);
    assert.doesNotMatch(out, /sr-only sm:not-sr-only/);
    assert.doesNotMatch(out, /sm:hidden/);
});

test('step track: entradas estranhas não rebentam', () => {
    assert.equal(normaliseCurrent(undefined, 5), 0);
    assert.equal(normaliseCurrent(NaN, 5), 0);
    assert.equal(normaliseCurrent(-3, 5), 0);
    assert.equal(normaliseCurrent(99, 5), 5);
    assert.equal(normaliseCurrent(1.7, 5), 1);
    assert.deepEqual(normaliseSteps(null), []);
    assert.deepEqual(normaliseSteps(['A', null, { label: 'B' }, { }]).map((s) => s.label), ['A', 'B', '']);
    assert.equal(stepState(0, 0), 'current');
    const empty = html(StepTrack, { steps: [] });
    assert.doesNotMatch(empty, /<li/);
    assert.doesNotMatch(empty, />Passo |Concluído/);
});

// ---------------------------------------------------------------- Checklist
test('checklist: <ul role=list> com nome; feito/em falta por escrito e em data-*', () => {
    const out = html(Checklist, { label: 'Documentos obrigatórios' },
        h(ChecklistItem, { label: 'Cartão de Cidadão', done: true, key: 1 }),
        h(ChecklistItem, { label: 'Recibo de vencimento', key: 2 }));
    assert.match(out, /<ul role="list" aria-label="Documentos obrigatórios"/);
    assert.deepEqual([...out.matchAll(/data-checklist-item="(\w+)"/g)].map((m) => m[1]), ['done', 'pending']);
    assert.match(out, /Cartão de Cidadão<\/span><span class="sr-only">, concluído<\/span>/);
    assert.match(out, /Recibo de vencimento<\/span><span class="sr-only">, em falta<\/span>/);
});

test('checklist: caixa escura com visto quando feito, vazia e contornada quando em falta', () => {
    const done = html(ChecklistItem, { label: 'x', done: true });
    const pend = html(ChecklistItem, { label: 'x' });
    assert.match(done, /<span aria-hidden="true" class="[^"]*border-action-selected bg-action-selected text-fg-inverse"><svg/);
    assert.match(pend, /<span aria-hidden="true" class="[^"]*border-fg-secondary bg-surface-raised"><\/span>/);
    assert.ok(ratio(semantic.fg.secondary, semantic.surface.raised) >= 3 && ratio(semantic.fg.secondary, semantic.surface.DEFAULT) >= 3, 'caixa em falta ≥ 3:1');
    assert.match(done, /min-h-11/, 'linha com 44 px de altura mínima');
    // caixa quadrada: rounded-lg num quadrado de 20 px fica um círculo (parece um radio)
    assert.match(pend, /size-5 shrink-0 items-center justify-center rounded-none border/);
    assert.doesNotMatch(pend + done, /rounded-(lg|full|2xl)/);
});

test('checklist: dica e ação opcionais; contador «N de T» só com showCount', () => {
    const btn = h('button', { type: 'button' }, 'Pedir');
    const out = html(ChecklistItem, { label: 'IRS', hint: 'Falta enviar', action: btn });
    assert.match(out, /<span class="block break-words text-xs text-fg-secondary">Falta enviar<\/span>/);
    assert.match(out, /<span class="shrink-0"><button type="button">Pedir<\/button><\/span>/);
    assert.doesNotMatch(html(ChecklistItem, { label: 'IRS' }), /text-xs|shrink-0"/);

    const items = [h(ChecklistItem, { label: 'a', done: true, key: 1 }), null, h(ChecklistItem, { label: 'b', key: 2 }), h(ChecklistItem, { label: 'c', done: true, key: 3 })];
    assert.deepEqual(checklistCount(items), { done: 2, total: 3 });
    assert.match(html(Checklist, { label: 'x', showCount: true }, ...items), /tabular-nums">2 de 3<\/p>/);
    assert.doesNotMatch(html(Checklist, { label: 'x' }, ...items), / de /);
});

test('checklist: aria-label passado em props não é apagado', () => {
    assert.match(html(Checklist, { 'aria-label': 'Passos do fecho' }), /aria-label="Passos do fecho"/);
});

// ---------------------------------------------------------------- review LOWs / mutations
test('step track: linha horizontal sai do centro do círculo até ao centro do seguinte', () => {
    const out = html(StepTrack, { steps: FIVE, current: 1 });
    const line = out.match(/data-step-line="" class="([^"]*)"/)[1].split(' ');
    for (const c of ['absolute', 'left-1/2', 'top-3.5', 'h-0.5', 'w-full', '-translate-y-1/2']) assert.ok(line.includes(c), c);
    assert.match(out, /<li data-step="done" class="relative flex min-w-0 flex-1 flex-col items-center/);
    assert.match(out, /size-7/, 'top-3.5 = metade de size-7');
});

test('step track: linha vertical centrada no círculo e até ao seguinte; espaço entre passos', () => {
    const out = html(StepTrack, { steps: FIVE, current: 1, orientation: 'vertical' });
    const line = out.match(/data-step-line="" class="([^"]*)"/)[1].split(' ');
    for (const c of ['left-3.5', 'top-7', 'bottom-0', 'w-0.5', '-translate-x-1/2']) assert.ok(line.includes(c), c);
    assert.match(out, /items-start gap-3 pb-4 last:pb-0/);
});

test('step track: nome do passo atual a negrito e escuro, nomes longos quebram, className no invólucro', () => {
    const out = html(StepTrack, { steps: FIVE, current: 1, className: 'mt-6' });
    assert.match(out, /^<div class="mt-6" data-step-track="horizontal">/);
    assert.match(out, /break-words[^"]*font-semibold text-fg-primary">Cartão de Cidadão/);
    assert.match(out, /break-words[^"]*text-fg-secondary">Seguro/);
    assert.doesNotMatch(out, /truncate/);
});

test('step track: aria-label do chamador não é trocado por «Passos»', () => {
    assert.match(html(StepTrack, { steps: FIVE, 'aria-label': 'Fecho do mês', label: undefined }), /<ol aria-label="Fecho do mês"/);
});

test('checklist: contagem atravessa fragmentos e ignora o que não é ChecklistItem; «N de T» descreve a lista', () => {
    const frag = h(React.Fragment, null, h(ChecklistItem, { label: 'a', done: true, key: 1 }), h(ChecklistItem, { label: 'b', key: 2 }));
    assert.deepEqual(checklistCount([frag, h('li', { key: 'x' }, 'outro')]), { done: 1, total: 2 });
    const out = html(Checklist, { label: 'Docs', showCount: true }, frag);
    const id = out.match(/<p id="([^"]+)"/)[1];
    assert.match(out, new RegExp(`aria-describedby="${id.replace(/[:]/g, '\\$&')}"`));
    assert.match(out, />1 de 2<\/p>/);
    assert.doesNotMatch(html(Checklist, { label: 'Docs' }, frag), /aria-describedby/);
});

test('checklist: linhas separadas, texto ocupa o espaço, aviso em dev sem nome', () => {
    const out = html(Checklist, { label: 'x' }, h(ChecklistItem, { label: 'a' }));
    assert.match(out, /class="divide-y divide-line-subtle"/);
    assert.match(out, /<span class="min-w-0 flex-1">/);
});
