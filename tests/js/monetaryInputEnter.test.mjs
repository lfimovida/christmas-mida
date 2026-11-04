// LF-1589 — «Valor de Aquisição» perdia-se ao carregar Enter no campo.
//
// O MonetaryInput só passava o valor ao formulário no blur. Enter submete o
// formulário ANTES do blur, por isso o valor seguia vazio (Tab funcionava).
// Aqui o componente corre com um runtime mínimo de hooks (sem DOM): escreve-se
// no campo e mede-se o que o pai já recebeu SEM nunca chamar onBlur.
//
// Correr: `node tests/js/monetaryInputEnter.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { build } from 'esbuild';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const dir = bundleDir('monetary-enter-');

writeFileSync(join(dir, 'react-shim.js'), `
const state = { slots: [], i: 0 };
export const __reset = () => { state.i = 0; };
export const __fresh = () => { state.i = 0; state.slots = []; };
export const useState = (init) => {
  const i = state.i++;
  if (!(i in state.slots)) state.slots[i] = typeof init === 'function' ? init() : init;
  return [state.slots[i], (v) => { state.slots[i] = v; }];
};
export const useRef = (init) => {
  const i = state.i++;
  if (!(i in state.slots)) state.slots[i] = { current: init };
  return state.slots[i];
};
export const useEffect = () => {};
export const useId = () => ':r0:';
export const forwardRef = (fn) => fn;
export default { useState, useRef, useEffect, useId, forwardRef };
`);
writeFileSync(join(dir, 'stub.jsx'), `export default function T() { return null; }`);
writeFileSync(join(dir, 'entry.jsx'), `
import MonetaryInput from '@/Components/MonetaryInput';
import { __fresh } from 'react';
export const render = (props) => { __fresh(); return MonetaryInput(props, null); };
`);
const out = join(dir, 'out.mjs');
await build({
    entryPoints: [join(dir, 'entry.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    external: ['react/jsx-runtime'],
    alias: {
        '@/Components/TitleWithErrorInput': join(dir, 'stub.jsx'),
        '@': join(root, 'resources/js'),
    },
    plugins: [{
        name: 'react-shim',
        setup(b) {
            b.onResolve({ filter: /^react$/ }, () => ({ path: join(dir, 'react-shim.js') }));
        },
    }],
    logLevel: 'silent',
});
const { render } = await import(pathToFileURL(out).href);

// Walk the returned element tree to the <input>.
const findInput = (el) => {
    if (!el || typeof el !== 'object') return null;
    if (el.type === 'input') return el.props;
    for (const k of [].concat(el.props?.children ?? [])) {
        const r = findInput(k);
        if (r) return r;
    }
    return null;
};

test('typing pushes the canonical value upstream without any blur (Enter case)', () => {
    const received = [];
    const input = findInput(render({ value: '', onChange: (e) => received.push(e.target.value) }));
    input.onChange({ target: { value: '250000' } });
    assert.deepStrictEqual(received, ['250000']);
});

test('PT formatted input is normalised upstream while typing', () => {
    const received = [];
    const input = findInput(render({ value: '', onChange: (e) => received.push(e.target.value) }));
    input.onChange({ target: { value: '1.234,56' } });
    assert.deepStrictEqual(received, ['1234.56']);
});

test('non-numeric characters are still rejected', () => {
    const received = [];
    const input = findInput(render({ value: '', onChange: (e) => received.push(e.target.value) }));
    input.onChange({ target: { value: 'abc' } });
    assert.deepStrictEqual(received, []);
});

test('blur does not re-emit an unchanged value', () => {
    const received = [];
    const input = findInput(render({ value: '100', onChange: (e) => received.push(e.target.value) }));
    input.onBlur({});
    assert.deepStrictEqual(received, []);
});

// LF-1612 — o ponto único é milhares em pt-PT («250.000» = 250 000, não 250).
test('«250.000» typed then Enter sends 250000 (no blur)', () => {
    const received = [];
    const input = findInput(render({ value: '', onChange: (e) => received.push(e.target.value) }));
    input.onChange({ target: { value: '250.000' } });
    assert.deepStrictEqual(received, ['250000']);
});

test('typing 1.234.567 key by key ends on 1234567', () => {
    const received = [];
    const input = findInput(render({ value: '', onChange: (e) => received.push(e.target.value) }));
    for (const v of ['1', '1.', '1.2', '1.23', '1.234', '1.234.', '1.234.5', '1.234.56', '1.234.567']) {
        input.onChange({ target: { value: v } });
    }
    assert.strictEqual(received[received.length - 1], '1234567');
});

test('pasting a space-grouped value is accepted, not rejected', () => {
    const received = [];
    const input = findInput(render({ value: '', onChange: (e) => received.push(e.target.value) }));
    input.onChange({ target: { value: '1\u00A0234,56' } });
    assert.deepStrictEqual(received, ['1234.56']);
});
