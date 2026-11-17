// LF-1132 — o sinal de que há mensagens WhatsApp por associar: o contador no
// menu da conta (AuthenticatedLayout). O servidor partilha
// `whatsappUnmatchedCount`: null para quem não tem a página, um número para a
// gestão de crédito. Aqui renderiza-se o layout REAL com os três casos.
//
// Correr: `node tests/js/whatsappUnmatchedMenuCounter.test.mjs`.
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
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__pageProps ?? {} });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`;
const NULL_STUB = `export default function Nothing() { return null; }`;
// O conteúdo do menu é desenhado (ao contrário do greetingName), para ler a entrada.
const DROPDOWN_STUB = `
import React from 'react';
const Pass = ({ children }) => React.createElement(React.Fragment, null, children);
const Dropdown = Pass;
Dropdown.Trigger = ({ label, children }) => React.createElement('button', { 'aria-label': label }, children);
Dropdown.Content = Pass;
Dropdown.Link = ({ href, children }) => React.createElement('a', { href }, children);
export default Dropdown;
`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { location: { search: '', pathname: '/', origin: 'http://localhost' }, history: { state: {}, replaceState() {} }, addEventListener() {}, removeEventListener() {} };

const dir = bundleDir('wa-unmatched-menu-');
const stub = (name, src) => { const p = join(dir, `${name}.js`); writeFileSync(p, src); return p; };
const inertia = stub('inertia', INERTIA_STUB);
const nothing = stub('nothing', NULL_STUB);
const dropdown = stub('dropdown', DROPDOWN_STUB);

const out = join(dir, 'layout.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Layouts/AuthenticatedLayout.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertia },
    plugins: [{
        name: 'stubs',
        setup(b) {
            b.onResolve({ filter: /Components\/Dropdown$/ }, () => ({ path: dropdown }));
            b.onResolve({ filter: /Components\/(NewsContainer|SeoHead|ApplicationLogo)$/ }, () => ({ path: nothing }));
            b.onResolve({ filter: /Components\/Tickets\/NewTicketModal$/ }, () => ({ path: nothing }));
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});

const { default: AuthenticatedLayout } = await import(pathToFileURL(out).href);

const render = (whatsappUnmatchedCount) => {
    globalThis.__pageProps = { unreadNotificationsCount: 0, whatsappUnmatchedCount };
    return renderToStaticMarkup(React.createElement(AuthenticatedLayout, { user: { name: 'Ana Matos', roles: ['CreditManager'] } }, null));
};

const LINK = '/__route__/whatsapp-unmatched.index';

let failures = 0;
const check = (label, fn) => {
    try {
        fn();
        console.log(`  ok  ${label}`);
    } catch (e) {
        failures++;
        console.log(`  FAIL ${label}\n       ${e.message}`);
    }
};

check('sem acesso (null) → sem entrada nem ponto', () => {
    const html = render(null);
    assert.ok(!html.includes(LINK), 'entrada desenhada sem acesso');
    assert.ok(!html.includes('whatsapp-unmatched-badge'));
    assert.ok(html.includes('aria-label="Menu da conta"'));
});

check('prop ausente → sem entrada', () => {
    const html = render(undefined);
    assert.ok(!html.includes(LINK));
});

check('com acesso e nada à espera → entrada sem número nem ponto', () => {
    const html = render(0);
    assert.ok(html.includes(LINK), 'sem a entrada para a gestão de crédito');
    assert.ok(!html.includes('whatsapp-unmatched-badge'));
    assert.ok(!html.includes('WhatsApp por associar (0)'));
});

check('3 à espera → ponto com 3 no menu, entrada com (3) e nome acessível com o número', () => {
    const html = render(3);
    assert.ok(html.includes(LINK));
    assert.ok(html.includes('WhatsApp por associar <!-- -->(3)') || html.includes('WhatsApp por associar (3)'), html);
    assert.ok(html.includes('whatsapp-unmatched-badge'), 'sem o ponto no menu');
    assert.ok(html.includes('Menu da conta (3 mensagens WhatsApp por associar)'));
});

check('1 à espera → singular', () => {
    assert.ok(render(1).includes('Menu da conta (1 mensagem WhatsApp por associar)'));
});

if (failures) {
    console.log(`\n${failures} falha(s)`);
    process.exit(1);
}
