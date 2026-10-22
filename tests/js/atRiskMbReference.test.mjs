// LF-100229 — a caixa Multibanco do pop-up de "2.º mês em atraso".
//
// Antes, a entidade e a referência eram literais vazios no JSX: o consultor via
// uma caixa de pagamento sem os dois números de que o cliente precisa. Agora
// vêm do snapshot da Real Vida, e sem referência a caixa não é desenhada.
//
// Assere o HTML REAL do componente e não uma função auxiliar: o defeito vivia
// no JSX, onde nenhum teste de unidade lhe chegava.
//
// Correr: `node tests/js/atRiskMbReference.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// O pop-up lê `usePage().props`, por isso o stub serve os props que o teste
// puser no global — é o que permite renderizar o mesmo componente com e sem
// referência. (Harness próprio e não o renderPage.mjs partilhado: esse só
// carrega páginas e está a ser alterado noutro PR.)
const INERTIA_STUB = `
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__LF_TEST_PROPS__ || {} });
export const Link = () => null;
export const Head = () => null;
`;

// LF-100369 B4: o pop-up é o `@/Components/Modal` (Headless UI), que monta num
// portal e sem DOM não desenha nada. Aqui entra um duplo que cumpre o CONTRATO
// do Modal — `show` falso = nada; role="dialog" + aria-modal com o nome do
// `labelledBy`; Esc → `onClose` (ou `onEscape` se não for `closeable`);
// `initialFocus` recebe o foco ao abrir. O que se testa é o pop-up.
const MODAL_STUB = `
import React, { useEffect } from 'react';
export default function Modal({ show = false, children, closeable = true, onClose = () => {}, onEscape, labelledBy, initialFocus }) {
    useEffect(() => {
        if (!show || typeof document === 'undefined' || typeof document.addEventListener !== 'function') return undefined;
        const onKey = (e) => { if (e.key === 'Escape') { if (closeable) onClose(); else if (onEscape) onEscape(); } };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [show, closeable, onClose, onEscape]);
    useEffect(() => { if (show) initialFocus?.current?.focus?.(); }, [show]);
    return show ? React.createElement('div', { role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': labelledBy }, children) : null;
}
`;

globalThis.route = (name) => '/__route__/' + name;

const dir = bundleDir('atrisk-');
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, INERTIA_STUB);
const modalStub = join(dir, 'modal-stub.jsx');
writeFileSync(modalStub, MODAL_STUB);
const out = join(dir, 'popup.mjs');

await build({
    entryPoints: [join(root, 'resources/js/Components/Homepage/AtRiskPopup.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': stub, '@/Components/Modal': modalStub },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl' },
});

const AtRiskPopup = (await import(pathToFileURL(out).href)).default;

// O localStorage não existe no node; o pop-up já o protege com try/catch, mas
// sem ele o "fechado hoje" arrancaria indefinido. Um stub vazio = nada fechado.
globalThis.localStorage = { getItem: () => null, setItem: () => {}, removeItem: () => {} };

const render = (policy) => {
    globalThis.__LF_TEST_PROPS__ = { atRiskPolicies: [policy] };
    return renderToStaticMarkup(React.createElement(AtRiskPopup));
};

const level4 = (over = {}) => ({
    number: 'POL-1', name: 'Cliente De Teste', days: 40, amount: 120.5, level: 4, ...over,
});

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }

test('a entidade e a referência aparecem no ecrã', () => {
    const html = render(level4({ entity: '21800', reference: '123456789012345' }));
    assert.ok(html.includes('21800'), 'a entidade devia estar no HTML');
    assert.ok(html.includes('123456789012345'), 'a referência devia estar no HTML');
    assert.ok(html.includes('MULTIBANCO'), 'a caixa MB devia ser desenhada');
});

test('sem referência a caixa MB não é desenhada', () => {
    const html = render(level4({ entity: null, reference: null }));
    assert.ok(!html.includes('MULTIBANCO'), 'uma caixa de pagamento vazia é pior do que nenhuma');
    assert.ok(!html.includes('Referência'), 'não deve sobrar a etiqueta sem valor');
    assert.ok(html.includes('Mês em Atraso') || html.includes('atraso'), 'o resto do pop-up continua lá');
});

test('a entidade sozinha, sem referência, também não desenha a caixa', () => {
    const html = render(level4({ entity: '21800', reference: null }));
    assert.ok(!html.includes('MULTIBANCO'), 'meia referência não serve para pagar');
});

test('referência sem entidade também não desenha a caixa', () => {
    // A Real Vida manda "0" na entidade dos recibos de débito direto; o
    // importador guarda null, e sem entidade a referência não se paga.
    const html = render(level4({ entity: null, reference: '123456789' }));
    assert.ok(!html.includes('MULTIBANCO'), 'uma referência sem entidade não se marca no multibanco');
});

test('os outros níveis continuam sem caixa MB', () => {
    const html = render(level4({ level: 3, entity: '21800', reference: '123456789012345' }));
    assert.ok(!html.includes('MULTIBANCO'), 'a caixa MB é só do nível 4');
});

console.log(`\n${passed} passed`);
