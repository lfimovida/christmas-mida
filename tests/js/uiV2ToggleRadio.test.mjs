// LF-100774 — Toggle e Radio do kit 2.0 (Figma «Design System · Componentes»,
// Ações e campos 703-1118). Ainda sem ecrãs a usá-los: o teste prova as regras
// no HTML e a lógica de teclado/clique com funções puras; o foco real e o
// clique no rótulo são verificados no Chrome (harness).
//
//   node --test tests/js/uiV2ToggleRadio.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule } from './renderPage.mjs';

const toggleMod = await loadModule('Components/ui/v2/toggle.jsx');
const radioMod = await loadModule('Components/ui/v2/radio.jsx');
const Toggle = toggleMod.default;
const { toggleNext, toggleTrackClass, toggleKnobClass } = toggleMod;
const RadioGroup = radioMod.default;
const { radioOptions, tabStopIndex, radioKeyIndex, radioKeyAction, chooseResult, radioDotClass } = radioMod;
const h = React.createElement;
const html = (C, p) => renderToStaticMarkup(h(C, p));

const { semantic } = await import(resolve(dirname(fileURLToPath(import.meta.url)), '..', '..', 'design-tokens.js'));
const rgb = (hex) => hex.slice(1, 7).match(/\w\w/g).map((x) => parseInt(x, 16));
const lum = (hex) => rgb(hex).map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)).reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0);
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };

// ---------------------------------------------------------------- Toggle
test('toggle: <button role="switch"> com aria-checked; off = bg/hover, on = action/selected', () => {
    const off = html(Toggle, { 'aria-label': 'Lembretes', checked: false });
    assert.match(off, /^<button type="button" role="switch" id="toggle-[^"]+" aria-checked="false" data-state="off"/);
    assert.match(off, /bg-surface-hover/);
    assert.doesNotMatch(off, /bg-action-selected/);
    assert.match(off, /aria-label="Lembretes"/);
    const on = html(Toggle, { 'aria-label': 'Lembretes', checked: true });
    assert.match(on, /aria-checked="true" data-state="on"/);
    assert.match(on, /bg-action-selected/);
    assert.match(on, /translate-x-5/);
    // knob branco sobre o trilho escuro (on) é bem visível
    assert.ok(ratio(semantic.surface.raised, semantic.action.selected) >= 3);
});

test('toggle: trilho 44×24 com alvo de toque 44 px (::before), foco visível só por teclado', () => {
    const out = html(Toggle, { 'aria-label': 'x' });
    assert.match(out, /h-6 w-11/);
    assert.match(out, /before:absolute before:inset-x-0 before:-inset-y-2\.5/);
    assert.match(out, /focus-visible:ring-2 focus-visible:ring-line-focus/);
    assert.match(out, /<span aria-hidden="true" class="pointer-events-none block size-5 rounded-full bg-surface-raised/);
});

test('toggle: com rótulo — <label for> aponta para o switch e a descrição fica ligada', () => {
    const out = html(Toggle, { id: 'gc', label: 'Sincronizar com o Google Calendar', description: 'Só os teus eventos', checked: false });
    assert.match(out, /^<div class="flex min-h-11 items-center justify-between gap-4">/);
    assert.match(out, /<label for="gc" class="[^"]*cursor-pointer[^"]*">Sincronizar com o Google Calendar<\/label>/);
    assert.match(out, /<span id="gc-desc" class="block text-xs text-fg-secondary">Só os teus eventos<\/span>/);
    assert.match(out, /role="switch" id="gc" aria-checked="false" aria-describedby="gc-desc"/);
    assert.ok(ratio(semantic.fg.secondary, semantic.surface.raised) >= 4.5);
    assert.ok(ratio(semantic.fg.primary, semantic.surface.raised) >= 4.5);
});

test('toggle: disabled — não clica, não foca, 40 %', () => {
    const out = html(Toggle, { 'aria-label': 'x', disabled: true, checked: true });
    assert.match(out, /disabled=""/);
    assert.match(out, /disabled:opacity-40/);
    assert.equal(toggleNext(true, true), null);
    assert.equal(toggleNext(true, false), false);
    assert.equal(toggleNext(false, false), true);
    const lab = html(Toggle, { id: 'd', label: 'L', disabled: true });
    assert.match(lab, /<label for="d" class="[^"]*cursor-not-allowed opacity-40/);
});

test('toggle: defaultChecked sem checked = não controlado; className vai para a linha quando há rótulo', () => {
    assert.match(html(Toggle, { 'aria-label': 'x', defaultChecked: true }), /aria-checked="true"/);
    assert.match(html(Toggle, { 'aria-label': 'x', checked: null, defaultChecked: true }), /aria-checked="true"/);
    assert.match(html(Toggle, { 'aria-label': 'x', className: 'ml-2' }), /^<button[^>]*class="[^"]*ml-2/);
    const lab = html(Toggle, { label: 'L', className: 'ml-2' });
    assert.match(lab, /^<div class="[^"]*ml-2">/);
    assert.doesNotMatch(lab, /<button[^>]*ml-2/);
    assert.equal(toggleTrackClass(true), 'bg-action-selected');
    assert.equal(toggleKnobClass(false), 'translate-x-0');
});

// ---------------------------------------------------------------- Radio
const MOTIVOS = [
    { value: 'preco', label: 'Preço' },
    { value: 'banco', label: 'Escolheu outro banco', description: 'Indica qual nas notas' },
    { value: 'desistiu', label: 'Desistiu', disabled: true },
    { value: 'outro', label: 'Outro' },
];

test('radio: radiogroup com nome; uma opção aria-checked e só ela no Tab', () => {
    const out = html(RadioGroup, { label: 'Motivo de perda', options: MOTIVOS, value: 'banco' });
    assert.match(out, /^<div role="radiogroup" aria-labelledby="(radio-[^"]+-label)" class="flex flex-col"><span id="\1"[^>]*>Motivo de perda<\/span>/);
    assert.equal(out.match(/role="radio"/g).length, 4);
    assert.equal(out.match(/aria-checked="true"/g).length, 1);
    assert.match(out, /role="radio" aria-checked="true" aria-describedby="[^"]+" data-state="on" tabindex="0"/);
    assert.equal(out.match(/tabindex="0"/g).length, 1);
    assert.match(out, />Escolheu outro banco<\/span><span id="[^"]+" class="block text-xs text-fg-secondary">Indica qual nas notas<\/span>/);
});

test('radio: Off = bg/surface-raised + border/strong; On = action/selected com ponto claro', () => {
    const out = html(RadioGroup, { 'aria-label': 'Perfil', options: MOTIVOS, value: 'preco' });
    assert.match(out, /aria-label="Perfil"/);
    assert.match(out, /data-state="on"[^>]*>.*?border-action-selected bg-action-selected[^"]*"><span class="block size-2 rounded-full bg-surface-raised"><\/span>/);
    assert.match(out, /border-line-strong bg-surface-raised/);
    assert.match(out, /min-h-11/);
    assert.match(out, /focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-line-focus/);
    assert.equal(radioDotClass(false), 'border-line-strong bg-surface-raised');
    assert.ok(ratio(semantic.surface.raised, semantic.action.selected) >= 3);
});

test('radio: sem escolha (ou valor desconhecido/desativado) o Tab vai para a primeira ativa', () => {
    const list = radioOptions(MOTIVOS);
    assert.equal(tabStopIndex(list, undefined), 0);
    assert.equal(tabStopIndex(list, 'nope'), 0);
    assert.equal(tabStopIndex(list, 'desistiu'), 0, 'opção desativada não fica com o Tab');
    assert.equal(tabStopIndex(list, 'outro'), 3);
    assert.equal(tabStopIndex([{ value: 'a', disabled: true }, { value: 'b' }], null), 1);
    assert.equal(tabStopIndex(list, 'outro', true), -1, 'grupo desativado: nenhum Tab');
    const out = html(RadioGroup, { 'aria-label': 'x', options: MOTIVOS, value: 'nope' });
    assert.doesNotMatch(out, /aria-checked="true"/);
    assert.match(out, /^<div[^>]*><button[^>]*tabindex="0"/);
    // «2» do URL encontra a opção 2
    assert.match(html(RadioGroup, { 'aria-label': 'x', options: [{ value: 1, label: 'Um' }, { value: 2, label: 'Dois' }], value: '2' }), /aria-checked="true"[^>]*>.*Dois/);
});

test('radio: setas andam e escolhem, dão a volta e saltam as desativadas; o resto não faz nada', () => {
    const list = radioOptions(MOTIVOS);
    assert.equal(radioKeyIndex('ArrowDown', 0, list), 1);
    assert.equal(radioKeyIndex('ArrowRight', 1, list), 3, 'salta «Desistiu» (desativada)');
    assert.equal(radioKeyIndex('ArrowDown', 3, list), 0, 'volta ao início');
    assert.equal(radioKeyIndex('ArrowUp', 0, list), 3);
    assert.equal(radioKeyIndex('ArrowLeft', 3, list), 1);
    assert.equal(radioKeyIndex('Tab', 0, list), null);
    assert.equal(radioKeyIndex('ArrowDown', 0, [{ value: 'a' }, { value: 'b', disabled: true }]), null, 'só uma ativa: nada');
    assert.deepEqual(radioKeyAction('ArrowDown', 0, list), { prevent: true, focus: 1, choose: list[1] });
    assert.deepEqual(radioKeyAction(' ', 3, list), { prevent: true, focus: null, choose: list[3] });
    assert.deepEqual(radioKeyAction('Enter', 0, list), { prevent: false, focus: null, choose: null });
    assert.deepEqual(radioKeyAction('Tab', 0, list), { prevent: false, focus: null, choose: null });
    assert.deepEqual(radioKeyAction('ArrowDown', 0, list, true), { prevent: false, focus: null, choose: null });
    assert.deepEqual(radioKeyAction('ArrowDown', 9, list), { prevent: false, focus: null, choose: null });
});

test('radio: escolher só muda quando é outra opção ativa; grupo desativado desativa todas', () => {
    assert.deepEqual(chooseResult(MOTIVOS[0], 'preco'), { change: false });
    assert.deepEqual(chooseResult(MOTIVOS[1], 'preco'), { change: true });
    assert.deepEqual(chooseResult(MOTIVOS[2], 'preco'), { change: false });
    assert.deepEqual(chooseResult(MOTIVOS[1], 'preco', true), { change: false });
    assert.deepEqual(chooseResult({ value: 2 }, '2'), { change: false });
    assert.deepEqual(chooseResult(null, 'x'), { change: false });
    const out = html(RadioGroup, { 'aria-label': 'x', options: MOTIVOS, value: 'preco', disabled: true });
    assert.match(out, /aria-disabled="true"/);
    assert.equal(out.match(/disabled=""/g).length, 4);
    assert.doesNotMatch(out, /tabindex="0"/);
    assert.deepEqual(radioOptions([null, { label: 'sem valor' }, { value: 0, label: 'Zero' }]).map((o) => o.value), [0]);
    assert.match(html(RadioGroup, { 'aria-label': 'x', options: null }), /^<div role="radiogroup"[^>]*><\/div>$/);
});

// Os tokens do Figma para o estado «desligado» ficam abaixo de 3:1 contra o
// branco (WCAG 1.4.11). Este teste regista os valores atuais: se mudarem, o
// designer decidiu e o teste atualiza-se; não é para «corrigir» aqui.
test('contraste (registo): contorno do radio e trilho do toggle desligados vs branco', () => {
    const radioOff = ratio(semantic.line.strong, semantic.surface.raised);
    const toggleOff = ratio(semantic.surface.hover, semantic.surface.raised);
    assert.ok(radioOff > 2.2 && radioOff < 3, `border/strong ${radioOff.toFixed(2)}:1`);
    assert.ok(toggleOff > 1.2 && toggleOff < 3, `bg/hover ${toggleOff.toFixed(2)}:1`);
});
