// LF-100369 D1/D2/D5 — o que a app mostra quando o servidor manda um flash,
// quando uma navegação falha e quando uma página rebenta a desenhar.
//
//  • D1: `globalFlashToasts` — o «Não tem permissão para aceder a esta página.»
//    do RoleMiddleware chegava em `flash.error` e nenhum layout o desenhava.
//  • D5: `invalidResponseAction` — 500/419 deixam de abrir o iframe do Inertia.
//  • D2: a ErrorBoundary da app mostra o fallback com «Recarregar» e «Página
//    inicial» em vez de um ecrã em branco.
//
// Correr: `node tests/js/globalFeedback.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { build } from 'esbuild';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { render } from './reactHarness.mjs';
import { globalFlashToasts, toastId } from '../../resources/js/lib/flashToast.js';
import { invalidResponseAction } from '../../resources/js/lib/inertiaFeedback.js';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const page = (component, flash) => ({ component, props: { flash } });

test('D1: o erro de permissão do RoleMiddleware sai em toast na página inicial', () => {
    const out = globalFlashToasts(page('Homepage', { error: 'Não tem permissão para aceder a esta página.' }));
    assert.equal(out.length, 1, 'âncora: um toast');
    assert.equal(out[0].type, 'error');
    assert.equal(out[0].message, 'Não tem permissão para aceder a esta página.');
    assert.equal(out[0].id, 'error:Não tem permissão para aceder a esta página.');
});

test('D22: o sucesso também sai (ex.: «Processo criado com sucesso!» depois de criar um processo)', () => {
    const out = globalFlashToasts(page('ProcessManagement/Detail', { success: 'Processo criado com sucesso!' }));
    assert.equal(out.length, 1);
    assert.equal(out[0].type, 'success');
    assert.equal(out[0].message, 'Processo criado com sucesso!');
});

test('D1: sem flash, nada', () => {
    assert.deepEqual(globalFlashToasts(page('Homepage', { success: null, error: null, warning: null })), []);
    assert.deepEqual(globalFlashToasts({}), []);
});

test('D1: aviso + sucesso = UM toast de aviso com o sucesso na descrição', () => {
    const out = globalFlashToasts(page('Admin/Whatever', { success: 'Guardado.', warning: 'Atenção: 2 processos mudam.' }));
    assert.equal(out.length, 1);
    assert.equal(out[0].type, 'warning');
    assert.equal(out[0].message, 'Atenção: 2 processos mudam.');
    assert.equal(out[0].description, 'Guardado.');
});

test('D1: páginas que desenham o flash no ecrã não o repetem em toast', () => {
    assert.equal(globalFlashToasts(page('Admin/Whatever', { success: 'Lead criada.' })).length, 1, 'âncora: numa página qualquer sai');
    assert.deepEqual(globalFlashToasts(page('Leads/Index', { success: 'Lead criada.' })), [], 'Leads mostra a caixa verde');
    const micro = globalFlashToasts(page('Public/Microsite', { success: 'Obrigado!', error: 'Falhou.' }));
    assert.deepEqual(micro.map((t) => t.type), ['error'], 'o microsite só desenha o sucesso; o erro continua a sair');
});

test('D1: o id é o mesmo que um handleToast da página com o mesmo texto (não duplica)', () => {
    const [t] = globalFlashToasts(page('Admin/GeneralSettings', { success: 'Definições guardadas.' }));
    assert.equal(t.id, toastId({ type: 'success', message: 'Definições guardadas.' }));
    const src = readFileSync(join(root, 'resources/js/Components/toast.jsx'), 'utf8');
    // Só um texto tem id estável: duas mensagens JSX dariam ambas «[object Object]».
    assert.match(src, /const toastKey = id \?\? \(typeof message === 'string' \? toastId\(\{ type, message \}\) : undefined\)/);
    assert.equal((src.match(/id: toastKey,/g) || []).length, 4, 'os 4 tipos de toast usam o id');
});

test('D1/D5: app.jsx liga as regras aos eventos do router', () => {
    const src = readFileSync(join(root, 'resources/js/app.jsx'), 'utf8');
    // LF-1622 — the flash owner (lib/serverFlash) is fed by the three events:
    // navigate (first page only), success (every visit, same URL included)
    // and finish (closes the response window).
    assert.match(src, /router\.on\('navigate',[\s\S]*?serverFlash\.navigate\(event\.detail\.page\)/);
    assert.match(src, /router\.on\('success', \(event\) => serverFlash\.success\(event\.detail\.page\)\)/);
    assert.match(src, /router\.on\('finish', \(\) => serverFlash\.finish\(\)\)/);
    // O «sem rede» é do LF-100070 (makeInertiaExceptionHandler); um segundo
    // tratador de `exception` daria dois toasts para a mesma falha.
    assert.equal((src.match(/router\.on\('exception'/g) || []).length, 1, 'um só tratador de exception');
    assert.match(src, /router\.on\('exception', makeInertiaExceptionHandler\(/);
    assert.match(src, /router\.on\('invalid',[\s\S]*?invalidResponseAction\(event\.detail\.response\?\.status\)/);
});

test('D5: 500 e 503 → toast em vez do iframe; 419 → aviso e recarregar; 404/422 → como sempre', () => {
    const e500 = invalidResponseAction(500);
    assert.equal(e500.prevent, true, 'âncora: 500 é interceptado');
    assert.equal(e500.toast.type, 'error');
    assert.equal(e500.reload, false);
    assert.equal(invalidResponseAction(503).prevent, true);
    const e419 = invalidResponseAction(419);
    assert.equal(e419.prevent, true);
    assert.equal(e419.reload, true);
    for (const s of [404, 403, 422, undefined]) {
        assert.deepEqual(invalidResponseAction(s), { prevent: false, toast: null, reload: false }, String(s));
    }
});

// ── D2: ErrorBoundary ───────────────────────────────────────────────────────
const dir = bundleDir('uifix-boundary-');
const out = join(dir, 'fallback.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Components/AppErrorBoundaryFallback.jsx')],
    outfile: out, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js') },
    loader: { '.jsx': 'jsx', '.js': 'jsx' },
});
const Fallback = (await import(pathToFileURL(out).href)).default;
const Sentry = await import('@sentry/react');

const textOf = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(textOf).join(' '));

test('D2: uma página que rebenta mostra o fallback com Recarregar e Página inicial', () => {
    const Boom = () => { throw new Error('render falhou'); };
    const Ok = () => React.createElement('p', null, 'página normal');
    const errors = console.error; console.error = () => {};
    try {
        const okTree = render(React.createElement(Sentry.ErrorBoundary, { fallback: React.createElement(Fallback) }, React.createElement(Ok)));
        assert.match(textOf(okTree), /página normal/, 'âncora: sem erro, a página aparece');
        const tree = render(React.createElement(Sentry.ErrorBoundary, { fallback: React.createElement(Fallback) }, React.createElement(Boom)));
        const text = textOf(tree);
        assert.match(text, /Algo correu mal/);
        assert.match(text, /Recarregar/);
        assert.match(text, /Página inicial/);
    } finally { console.error = errors; }
    const html = renderToStaticMarkup(React.createElement(Fallback));
    assert.match(html, /role="alert"/);
    assert.match(html, /href="\/"/);
});

test('D2: app.jsx embrulha o <App> na ErrorBoundary com este fallback', () => {
    const src = readFileSync(join(root, 'resources/js/app.jsx'), 'utf8');
    assert.match(src, /<Sentry\.ErrorBoundary fallback=\{<AppErrorBoundaryFallback \/>\}>\s*<App \{\.\.\.props\} \/>\s*<\/Sentry\.ErrorBoundary>/);
});

// LF-1622 — handleToast takes ONE object. `handleToast('success', msg)` left
// `type` and `message` undefined: the post-training follow-up toasts came out
// empty. No call in resources/js may pass positional arguments.
test('LF-1622: handleToast is never called with positional arguments', async () => {
    const { readdirSync, statSync } = await import('node:fs');
    const walk = (dir) => readdirSync(dir).flatMap((name) => {
        const p = join(dir, name);
        return statSync(p).isDirectory() ? walk(p) : /\.(jsx?|tsx?)$/.test(name) ? [p] : [];
    });
    const offenders = walk(join(root, 'resources/js'))
        .flatMap((file) => readFileSync(file, 'utf8').split('\n')
            .map((line, i) => (/\bhandleToast\(\s*['"`]/.test(line) ? `${file.slice(root.length + 1)}:${i + 1}` : null))
            .filter(Boolean));
    assert.deepEqual(offenders, []);
});
