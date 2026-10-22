// LF-100239 — every homepage pop-up shows the policy number, the full name and
// the client's phone; with no phone it says "Sem contacto registado".
//
// Asserts the REAL markup of both pop-ups (same harness as
// atRiskMbReference.test.mjs): the gap lived in the JSX.
//
// Run: `node tests/js/popupClientDetails.test.mjs`.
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
globalThis.localStorage = { getItem: () => null, setItem: () => {}, removeItem: () => {} };

const dir = bundleDir('popup-contact-');
const stub = join(dir, 'inertia-stub.js');
writeFileSync(stub, INERTIA_STUB);
const modalStub = join(dir, 'modal-stub.jsx');
writeFileSync(modalStub, MODAL_STUB);

async function load(component) {
    const out = join(dir, `${component}.mjs`);
    await build({
        entryPoints: [join(root, `resources/js/Components/Homepage/${component}.jsx`)],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        define: { 'import.meta.env': '{}' },
        external: ['react', 'react-dom', 'react/jsx-runtime'],
        alias: { '@': join(root, 'resources/js'), '@inertiajs/react': stub, '@/Components/Modal': modalStub },
        loader: { '.jsx': 'jsx', '.js': 'jsx' },
    });
    return (await import(pathToFileURL(out).href)).default;
}

const AtRiskPopup = await load('AtRiskPopup');
const BirthdayPopup = await load('BirthdayPopup');

const render = (Component, props) => {
    globalThis.__LF_TEST_PROPS__ = props;
    return renderToStaticMarkup(React.createElement(Component));
};

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }

const policy = (over = {}) => ({
    number: '7/163748', name: 'ANA MARIA DOS SANTOS', phone: '912345678', days: 30, amount: 50, level: 5, ...over,
});

for (const level of [1, 2, 3, 4, 5]) {
    test(`apólices em risco, nível ${level}: apólice, nome completo e telefone`, () => {
        const html = render(AtRiskPopup, { atRiskPolicies: [policy({ level })] });
        assert.ok(html.includes('Apólice n.º'), 'o número é o da apólice e diz-se assim');
        assert.ok(!html.includes('Cliente n°'), 'o rótulo antigo não sobra');
        assert.ok(html.includes('7/163748'));
        assert.ok(html.includes('ANA MARIA DOS SANTOS'), 'o nome aparece em todos os níveis');
        assert.ok(html.includes('912 345 678'), 'o telefone aparece, formatado');
        assert.ok(html.includes('href="tel:912345678"'));
    });
}

test('apólices em risco sem telefone: «Sem contacto registado»', () => {
    const html = render(AtRiskPopup, { atRiskPolicies: [policy({ phone: null })] });
    assert.ok(html.includes('Sem contacto registado'));
    assert.ok(!html.includes('tel:'));
});

test('aniversário (um cliente): apólice, nome completo e telefone', () => {
    const html = render(BirthdayPopup, {
        birthdaysToday: [{ number: '08/066219', name: 'Andrea de Lurdes Cordeiro Gaita', phone: '+351 917 777 777' }],
    });
    assert.ok(html.includes('Apólice n.º'));
    assert.ok(html.includes('08/066219'));
    assert.ok(html.includes('Andrea de Lurdes Cordeiro Gaita'));
    assert.ok(html.includes('+351 917 777 777'), 'um número internacional mostra-se como foi escrito');
    assert.ok(html.includes('href="tel:+351917777777"'));
});

test('aniversários (vários): cada cliente com apólice, nome e telefone, sem cortar o nome', () => {
    const html = render(BirthdayPopup, {
        birthdaysToday: [
            { number: 'P-1', name: 'Rui Pedro Costa', phone: '934000111' },
            { number: 'P-2', name: 'Marta Sofia Lopes', phone: null },
        ],
    });
    assert.ok(html.includes('Apólice n.º P-1') && html.includes('Apólice n.º P-2'));
    assert.ok(html.includes('934 000 111'));
    assert.ok(html.includes('Sem contacto registado'), 'o segundo cliente não tem telefone');
    assert.ok(!html.includes('truncate'), 'um nome cortado lia-se como «só o primeiro nome»');
});

// LF-100240 — «Acede ao processo» opens the pop-up's own policy, never the
// general "Apólices em Risco" list.
for (const level of [1, 2, 3, 4, 5]) {
    test(`apólices em risco, nível ${level}: «Acede ao processo» abre a apólice do pop-up`, () => {
        const html = render(AtRiskPopup, { atRiskPolicies: [policy({ level, process_url: '/revisao/apolice/42' })] });
        assert.ok(html.includes('href="/revisao/apolice/42"'), 'o botão leva à apólice mencionada');
        assert.ok(html.includes('Acede ao processo'));
        assert.ok(!html.includes('/__route__/reminders.at-risk'), 'nunca a lista geral');
    });
}

test('apólices em risco sem destino: sem botão morto', () => {
    const html = render(AtRiskPopup, { atRiskPolicies: [policy({ process_url: null })] });
    assert.ok(!html.includes('Acede ao processo'));
    assert.ok(html.includes('Fechar'));
});

test('aniversário (um cliente): «Entra em contacto» mantém-se e ganha «Acede ao processo»', () => {
    const html = render(BirthdayPopup, {
        birthdaysToday: [{ number: 'P-9', name: 'Rita Alves', phone: '936000003', process_url: '/revisao/apolice/9' }],
    });
    assert.ok(html.includes('Entra em contacto'));
    assert.ok(html.includes('href="/revisao/apolice/9"'));
});

test('aniversários (vários): cada cliente abre a sua própria apólice', () => {
    const html = render(BirthdayPopup, {
        birthdaysToday: [
            { number: 'P-1', name: 'Rui Pedro Costa', phone: '934000111', process_url: '/revisao/apolice/1' },
            { number: 'P-2', name: 'Marta Sofia Lopes', phone: null, process_url: '/revisao/apolice/2' },
        ],
    });
    assert.ok(html.includes('href="/revisao/apolice/1"') && html.includes('href="/revisao/apolice/2"'));
    assert.strictEqual(html.split('Acede ao processo').length - 1, 2);
});

console.log(`\n${passed} passed`);
