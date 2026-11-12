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
import { render, act } from './reactHarness.mjs';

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
    // checked={null} é controlado e desligado (o pai limpou), nunca cai no defaultChecked
    assert.match(html(Toggle, { 'aria-label': 'x', checked: null, defaultChecked: true }), /aria-checked="false"/);
    // descrição sem rótulo não é desenhada, logo nada aponta para ela
    assert.doesNotMatch(html(Toggle, { 'aria-label': 'x', description: 'd' }), /aria-describedby/);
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
    // nome = só o rótulo; a descrição entra por aria-describedby (não é lida duas vezes)
    const m = out.match(/role="radio" aria-checked="true" aria-labelledby="([^"]+)" aria-describedby="([^"]+)" data-state="on" tabindex="0"/);
    assert.ok(m, out);
    assert.match(out, new RegExp(`<span id="${m[1]}" class="block text-sm text-fg-primary">Escolheu outro banco</span><span id="${m[2]}"`));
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
    // Espaço fica com o clique nativo do botão (sem disparar duas vezes)
    assert.deepEqual(radioKeyAction(' ', 3, list), { prevent: false, focus: null, choose: null });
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

// ---------------------------------------------------------------- montados (reactHarness)
// Árvore real do React (estado + re-render), sem DOM: chamamos os handlers
// que o botão receberia e lemos os props depois do re-render.
const all = (node, pred, out = []) => {
    for (const c of node.children ?? []) { if (pred(c)) out.push(c); all(c, pred, out); }
    return out;
};
const ev = (key) => { const e = { key, defaultPrevented: false, prevented: 0, preventDefault() { this.prevented += 1; this.defaultPrevented = true; } }; return e; };

test('montado: toggle não controlado vira no clique e avisa uma vez; controlado só avisa', () => {
    const calls = [];
    const root = render(h(Toggle, { 'aria-label': 'x', onCheckedChange: (v) => calls.push(v) }));
    const sw = () => all(root, (n) => n.props?.role === 'switch')[0];
    assert.equal(sw().props['aria-checked'], false);
    act(() => sw().props.onClick(ev()));
    assert.equal(sw().props['aria-checked'], true);
    assert.deepEqual(calls, [true]);
    // onClick do chamador com preventDefault trava a mudança
    root.unmount();
    const r2 = render(h(Toggle, { 'aria-label': 'x', onClick: (e) => e.preventDefault(), onCheckedChange: (v) => calls.push(v) }));
    const sw2 = all(r2, (n) => n.props?.role === 'switch')[0];
    act(() => sw2.props.onClick(ev()));
    assert.equal(all(r2, (n) => n.props?.role === 'switch')[0].props['aria-checked'], false);
    assert.deepEqual(calls, [true]);
    r2.unmount();
    // controlado: o pai decide; sem mudar o prop, continua igual
    const r3 = render(h(Toggle, { 'aria-label': 'x', checked: false, onCheckedChange: (v) => calls.push(v) }));
    act(() => all(r3, (n) => n.props?.role === 'switch')[0].props.onClick(ev()));
    assert.equal(all(r3, (n) => n.props?.role === 'switch')[0].props['aria-checked'], false);
    assert.deepEqual(calls, [true, true]);
    r3.unmount();
});

test('montado: radio — clique escolhe, setas movem foco + escolha + Tab, desativada saltada', () => {
    const calls = [];
    const root = render(h(RadioGroup, { 'aria-label': 'x', options: MOTIVOS, onValueChange: (v) => calls.push(v) }));
    const radios = () => all(root, (n) => n.props?.role === 'radio');
    const focused = [];
    const arm = () => radios().forEach((n, i) => { n.focus = () => focused.push(i); });
    arm();
    assert.deepEqual(radios().map((n) => n.props.tabIndex), [0, -1, -1, -1]);
    act(() => radios()[1].props.onClick());
    assert.deepEqual(calls, ['banco']);
    assert.deepEqual(radios().map((n) => n.props['aria-checked']), [false, true, false, false]);
    assert.deepEqual(radios().map((n) => n.props.tabIndex), [-1, 0, -1, -1]);
    arm();
    let e = ev('ArrowDown');
    act(() => radios()[1].props.onKeyDown(e));
    assert.equal(e.prevented, 1);
    assert.deepEqual(focused, [3], 'salta «Desistiu»');
    assert.deepEqual(calls, ['banco', 'outro']);
    assert.deepEqual(radios().map((n) => n.props.tabIndex), [-1, -1, -1, 0]);
    // clicar de novo na escolhida (o clique nativo do Espaço) não avisa outra vez
    act(() => radios()[3].props.onClick());
    assert.deepEqual(calls, ['banco', 'outro']);
    e = ev(' ');
    act(() => radios()[3].props.onKeyDown(e));
    assert.equal(e.prevented, 0, 'Espaço não é travado: o botão faz o clique');
    e = ev('Tab');
    act(() => radios()[3].props.onKeyDown(e));
    assert.equal(e.prevented, 0);
    // clicar numa desativada não faz nada
    act(() => radios()[2].props.onClick());
    assert.deepEqual(calls, ['banco', 'outro']);
    root.unmount();
});

test('montado: radio controlado — o pai manda (value={null} limpa); grupo desativado ignora teclas', () => {
    const calls = [];
    const root = render(h(RadioGroup, { 'aria-label': 'x', options: MOTIVOS, value: null, defaultValue: 'preco', onValueChange: (v) => calls.push(v) }));
    const radios = () => all(root, (n) => n.props?.role === 'radio');
    radios().forEach((n) => { n.focus = () => {}; });
    assert.deepEqual(radios().map((n) => n.props['aria-checked']), [false, false, false, false], 'null = nada escolhido');
    act(() => radios()[0].props.onClick());
    assert.deepEqual(calls, ['preco']);
    assert.equal(radios()[0].props['aria-checked'], false, 'controlado: só muda quando o pai mudar o value');
    root.unmount();
    const r2 = render(h(RadioGroup, { 'aria-label': 'x', options: MOTIVOS, value: 'preco', disabled: true, onValueChange: (v) => calls.push(v) }));
    const e = ev('ArrowDown');
    act(() => all(r2, (n) => n.props?.role === 'radio')[0].props.onKeyDown(e));
    assert.equal(e.prevented, 0);
    assert.deepEqual(calls, ['preco']);
    r2.unmount();
});
