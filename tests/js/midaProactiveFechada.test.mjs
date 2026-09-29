// LF-100418 — a bolha «Para hoje» da Mida nasce FECHADA.
//
// Na validação de 39523dcfb (1440×900) a bolha abria sozinha no primeiro
// carregamento do painel e tapava o cartão «Total a Receber». Agora só o
// contador fica à vista sobre o botão da Mida; é ele que abre e fecha a bolha.
//
// Usa o reactHarness (render real com estado e efeitos): o resumo chega por um
// axios de teste, como chegaria do /web-api/mida/digest.
//
// Correr: `node tests/js/midaProactiveFechada.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { mkdtempSync, mkdirSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import React from 'react';
import { render, act } from './reactHarness.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'mida-proactive-'));
const out = join(dir, 'proactive.mjs');

await build({
    entryPoints: [join(root, 'resources/js/Components/Mida/MidaProactive.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js') },
    loader: { '.jsx': 'jsx', '.js': 'jsx' },
});

const MidaProactive = (await import(pathToFileURL(out).href)).default;

const store = new Map();
globalThis.document = { querySelector: () => null };
globalThis.window = {
    axios: {
        get: async () => ({
            data: {
                items: [
                    { key: 'a', text: 'Dois processos sem documentos há 7 dias', url: '/x', severity: 'warn' },
                    { key: 'b', text: 'Um aniversário hoje', url: '/y', severity: 'info' },
                ],
            },
        }),
    },
    localStorage: {
        getItem: (k) => (store.has(k) ? store.get(k) : null),
        setItem: (k, v) => store.set(k, String(v)),
    },
};

const walk = (node, fn) => { for (const c of node.children ?? []) { fn(c); walk(c, fn); } };
const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(''));
const buttons = (tree) => { const r = []; walk(tree, (n) => n.type === 'button' && r.push(n)); return r; };
const contador = (tree) => buttons(tree).find((b) => b.props['aria-expanded'] !== undefined);

let passed = 0;
async function test(name, fn) {
    await fn();
    passed++;
    console.log('  ok -', name);
}

await test('o resumo chega, o contador aparece e a bolha fica fechada', async () => {
    const tree = render(React.createElement(MidaProactive, { enabled: true, userId: 7 }));
    await act(async () => { await Promise.resolve(); });

    // Âncora positiva: o resumo chegou e o contador mostra os 2 itens.
    const c = contador(tree);
    assert.ok(c, 'o contador é um botão');
    assert.strictEqual(textOf(c), '2', 'o contador conta os 2 itens do resumo');
    assert.strictEqual(c.props['aria-expanded'], false, 'o contador diz que a bolha está fechada');
    assert.match(c.props.className, /focus-visible:ring-2/, 'o contador tem foco visível');
    assert.match(c.props.className, /\bh-6\b/, 'o contador mede 24 px (alvo mínimo de toque)');

    assert.ok(!textOf(tree).includes('Para hoje'), 'a bolha não pode abrir sozinha');
    assert.ok(!textOf(tree).includes('Um aniversário hoje'), 'nenhum item do resumo à vista sem clique');
});

await test('o contador abre a bolha e volta a fechá-la', async () => {
    const tree = render(React.createElement(MidaProactive, { enabled: true, userId: 8 }));
    await act(async () => { await Promise.resolve(); });

    act(() => contador(tree).props.onClick());
    assert.ok(textOf(tree).includes('Para hoje'), 'clicar no contador abre a bolha');
    assert.ok(textOf(tree).includes('Um aniversário hoje'), 'com os itens do resumo');
    assert.strictEqual(contador(tree).props['aria-expanded'], true);

    act(() => contador(tree).props.onClick());
    assert.ok(!textOf(tree).includes('Para hoje'), 'segundo clique fecha a bolha');
    // Fechar não é dispensar: o contador continua lá com os 2.
    assert.strictEqual(textOf(contador(tree)), '2', 'fechar a bolha não dispensa os itens');
});

console.log(`\n${passed} testes passaram.`);
