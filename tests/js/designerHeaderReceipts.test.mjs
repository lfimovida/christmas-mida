// LF-100429 (lacuna da revisão PR-428-fin-K) — o cabeçalho não oferece «Os
// meus recibos» nem as notificações à Designer 3D. Uma designer registada como
// «interno» ficava com um link que responde 403 (a rota é recusada por
// RestrictVisualDesigner). Até aqui só se verificava a prop
// restrictedToVisualAssets, nunca o layout: tirar a condição do JSX ficava
// verde.
//
// Renderiza o AuthenticatedLayout real, com o menu (Dropdown) aberto: os dois
// menus (desktop e telemóvel) contam.
//
// Correr: `node tests/js/designerHeaderReceipts.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

globalThis.__layoutProps = {};

const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__layoutProps });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`;
const NULL_STUB = `export default function Nothing() { return null; }`;
// O menu aberto: o conteúdo e cada link são desenhados.
const DROPDOWN_STUB = `
import React from 'react';
const Pass = ({ children }) => React.createElement(React.Fragment, null, children);
const Dropdown = Pass;
Dropdown.Trigger = () => null;
Dropdown.Content = Pass;
Dropdown.Link = ({ href, children }) => React.createElement('a', { href }, children);
export default Dropdown;
`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { location: { search: '', pathname: '/', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'designer-header-'));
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
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});

const { default: AuthenticatedLayout } = await import(pathToFileURL(out).href);

function render({ restricted }) {
    globalThis.__layoutProps = { unreadNotificationsCount: 0, restrictedToVisualAssets: restricted };
    const user = { name: 'Pessoa Interna', is_interno: true, roles: [{ name: restricted ? '3D Designer' : 'Consultant' }] };

    return renderToStaticMarkup(React.createElement(AuthenticatedLayout, { user }, React.createElement('main', null, 'conteúdo')));
}

const count = (html, href) => html.split(`href="${href}"`).length - 1;

test('um interno que não é Designer 3D vê «Os meus recibos» e as notificações nos dois menus', () => {
    const html = render({ restricted: false });
    assert.strictEqual(count(html, '/__route__/payments.my-receipts'), 2);
    assert.match(html, /Os meus recibos/);
    assert.ok(count(html, '/__route__/notifications.index') >= 2);
});

test('a Designer 3D interna não vê «Os meus recibos» nem as notificações', () => {
    const html = render({ restricted: true });
    // Âncora: o menu desenhou-se (o Perfil continua lá, nos dois menus).
    assert.strictEqual(count(html, '/__route__/profile.edit'), 2);
    assert.strictEqual(count(html, '/__route__/payments.my-receipts'), 0);
    assert.doesNotMatch(html, /Os meus recibos/);
    assert.strictEqual(count(html, '/__route__/notifications.index'), 0);
});
