// LF-1683 (Plataforma 2.0, B1) — a banda escura atrás de PLATFORM_V2_SHELL_ENABLED.
// Desligada (ou sem a prop): o cabeçalho de hoje, byte a byte. Ligada: a banda,
// com as mesmas entradas e as mesmas condições do menu de hoje (notificações,
// email dos processos, recibos, Designer 3D), «+ Novo» só com o que tem guarda.
//
// Mesmo arnês do designerHeaderReceipts (AuthenticatedLayout real, menus abertos).
// Correr: `node tests/js/platformV2ShellBand.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

globalThis.__layoutProps = {};

const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__layoutProps, component: globalThis.__component });
export const Link = ({ href, children, method, as, ...p }) => React.createElement('a', { href, ...p }, children);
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

const dir = bundleDir('shell-band-');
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

await build({
    entryPoints: [join(root, 'resources/js/Components/Shell/ShellBand.jsx')],
    outfile: join(dir, 'band.mjs'),
    bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertia },
    plugins: [{ name: 'stubs', setup(b) {
        b.onResolve({ filter: /Components\/Dropdown$/ }, () => ({ path: dropdown }));
        b.onResolve({ filter: /Components\/(NewsContainer|SeoHead|ApplicationLogo)$/ }, () => ({ path: nothing }));
    } }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});
const { default: AuthenticatedLayout } = await import(pathToFileURL(out).href);
const band = await import(pathToFileURL(out).href.replace('layout.mjs', 'band.mjs')).catch(() => null);


const USER = { name: 'Pedro Almeida Santos', is_interno: true, roles: [{ name: 'Consultant' }] };
function render(props = {}, { component = 'Leads/Index', user = USER } = {}) {
    globalThis.__layoutProps = { unreadNotificationsCount: 0, ...props };
    globalThis.__component = component;
    return renderToStaticMarkup(React.createElement(AuthenticatedLayout, { user }, React.createElement('p', null, 'conteúdo')));
}
const ON = { features: { platformV2Shell: true } };
const count = (html, needle) => html.split(needle).length - 1;

test('desligada: o cabeçalho de hoje, igual com a flag false, ausente ou com lixo', () => {
    const base = render({});
    assert.match(base, /bg-hero/);
    assert.doesNotMatch(base, /data-testid="shell-band"/);
    for (const features of [{ platformV2Shell: false }, { platformV2Shell: 'true' }, { experimental: true }, null]) {
        assert.strictEqual(render({ features }), base, `features=${JSON.stringify(features)}`);
    }
});

test('ligada: a banda substitui o herói, com fundo de página 2.0', () => {
    const html = render(ON);
    assert.match(html, /data-testid="shell-band"/);
    assert.doesNotMatch(html, /bg-hero/);
    assert.match(html, /bg-surface-band/);
    assert.match(html, /class="w-full min-h-screen bg-surface-page"/);
    // Uma página que escolheu o seu fundo fica com ele.
    assert.match(renderToStaticMarkup(React.createElement(AuthenticatedLayout, { user: USER, bgColor: 'bg-white' }, null)), /min-h-screen bg-white/);
});

test('ligada: sininho com o número por ler e o mesmo destino; menu da conta com as mesmas entradas', () => {
    const html = render({ ...ON, unreadNotificationsCount: 3 });
    assert.match(html, /aria-label="Notificações \(3 por ler\)"/);
    assert.ok(count(html, 'href="/__route__/notifications.index"') >= 2, 'sininho + entrada do menu');
    for (const r of ['profile.edit', 'tickets.index', 'payments.my-receipts', 'logout']) {
        assert.strictEqual(count(html, `href="/__route__/${r}"`), 1, r);
    }
    assert.match(html, /<button type="button"[^>]*>.*Novo ticket<\/button>/);
});

test('ligada: a Designer 3D não vê notificações nem recibos nem «Criar utilizador»', () => {
    const html = render({ ...ON, restrictedToVisualAssets: true, canRegisterStaff: true });
    assert.strictEqual(count(html, '/__route__/profile.edit'), 1, 'âncora: o menu desenhou-se');
    assert.strictEqual(count(html, '/__route__/notifications.index'), 0);
    assert.strictEqual(count(html, '/__route__/payments.my-receipts'), 0);
    assert.strictEqual(count(html, '/__route__/staff.create'), 0);
});

test('ligada: «Criar utilizador» só com canRegisterStaff; o envelope só com acesso à caixa', () => {
    assert.strictEqual(count(render(ON), '/__route__/staff.create'), 0);
    assert.strictEqual(count(render({ ...ON, canRegisterStaff: true }), '/__route__/staff.create'), 1);
    assert.strictEqual(count(render({ ...ON, canRegisterStaff: 'yes' }), '/__route__/staff.create'), 0, 'só true conta');
    assert.strictEqual(count(render(ON), '/__route__/process-email.inbox'), 0);
    const mail = render({ ...ON, routeAccess: { processEmail: true }, processEmailUnread: 2 });
    assert.match(mail, /aria-label="Email dos processos \(2 por ler\)"/);
});

test('ligada: a página inicial saúda pelo primeiro nome; as outras mostram as migalhas na banda', () => {
    const home = render(ON, { component: 'Homepage' });
    assert.match(home, /(Bom dia|Boa tarde|Boa noite), Pedro</);
    assert.doesNotMatch(home, /data-testid="breadcrumbs"/);
    const other = render(ON);
    assert.match(other, /data-testid="breadcrumbs" class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm"/);
});

test('ajudantes: saudação pela hora, primeiro nome, iniciais, data por extenso', () => {
    assert.ok(band, 'o módulo da banda carregou');
    // Hora de Lisboa, seja qual for o fuso do browser: novembro = UTC, julho = UTC+1.
    assert.strictEqual(band.greetingFor(new Date('2026-11-10T09:00:00Z')), 'Bom dia');
    assert.strictEqual(band.greetingFor(new Date('2026-11-10T15:00:00Z')), 'Boa tarde');
    assert.strictEqual(band.greetingFor(new Date('2026-11-10T22:00:00Z')), 'Boa noite');
    assert.strictEqual(band.greetingFor(new Date('2026-11-10T03:00:00Z')), 'Boa noite');
    assert.strictEqual(band.greetingFor(new Date('2026-07-10T11:30:00Z')), 'Boa tarde', '12:30 em Lisboa no verão');
    assert.strictEqual(band.greetingFor(new Date('2026-07-10T04:30:00Z')), 'Bom dia', '05:30 em Lisboa no verão');
    assert.strictEqual(band.firstName('  Ana   Rita Lopes '), 'Ana');
    assert.strictEqual(band.initials('Pedro Almeida Santos'), 'PS');
    assert.strictEqual(band.initials('Ângela'), 'Â');
    assert.strictEqual(band.initials(''), '');
    assert.match(band.longDate(new Date('2026-11-10T12:00:00Z')), /10 de novembro de 2026/);
});

test('ligada: as âncoras da visita guiada continuam na banda (manual, ticket, conta)', () => {
    const html = render(ON);
    for (const a of ['header-manual', 'header-ticket', 'user-menu']) {
        assert.strictEqual(count(html, `data-tour="${a}"`), 1, a);
    }
});
