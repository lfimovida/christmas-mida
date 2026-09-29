// LF-100391 — a caixa de tickets entra pela barra de topo, para qualquer
// utilizador autenticado: um botão «Novo ticket» ao lado do Manual (nos dois
// cabeçalhos, telemóvel e ecrã largo) e «Os meus tickets» no menu.
//
// Monta o layout real (AuthenticatedLayout.jsx) e a janela real
// (NewTicketModal.jsx) fora de um browser — o que também prende a regra da
// janela: não pode importar nada que mexa no document ao ser carregado, ou
// todos os testes que montam o layout deixam de correr.
//
// Correr: `node tests/js/ticketTopBarEntry.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: {
    unreadNotificationsCount: 0,
    ticketCategories: [
        { value: 'problema_plataforma', label: 'Problema na plataforma' },
        { value: 'tecnico', label: 'Acessos e questões técnicas' },
    ],
} });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`;
const NULL_STUB = `export default function Nothing() { return null; }`;
// O menu desenha os links (ao contrário do greetingName), para se ver «Os meus tickets».
const DROPDOWN_STUB = `
import React from 'react';
const Pass = ({ children }) => React.createElement(React.Fragment, null, children);
const Dropdown = Pass;
Dropdown.Trigger = Pass;
Dropdown.Content = Pass;
Dropdown.Link = ({ href, children }) => React.createElement('a', { href, 'data-menu': 'true' }, children);
export default Dropdown;
`;

globalThis.route = (name, id) => '/__route__/' + name + (id !== undefined ? '/' + id : '');
globalThis.window = { location: { search: '', pathname: '/', origin: 'http://localhost', href: 'http://localhost/' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'ticket-entry-'));
const stub = (name, src) => { const p = join(dir, `${name}.js`); writeFileSync(p, src); return p; };
const inertia = stub('inertia', INERTIA_STUB);
const nothing = stub('nothing', NULL_STUB);
const dropdown = stub('dropdown', DROPDOWN_STUB);

async function load(entry, name) {
    const out = join(dir, `${name}.mjs`);
    await build({
        entryPoints: [join(root, entry)],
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
    return (await import(pathToFileURL(out).href)).default;
}

const AuthenticatedLayout = await load('resources/js/Layouts/AuthenticatedLayout.jsx', 'layout');
const NewTicketModal = await load('resources/js/Components/Tickets/NewTicketModal.jsx', 'modal');

const layout = renderToStaticMarkup(React.createElement(AuthenticatedLayout, { user: { name: 'Ana Matos', roles: [] }, news: false }, null));

// Âncora positiva: o layout desenhou-se (a saudação e o Manual estão lá).
assert.match(layout, />Olá Ana M\.</, 'o layout não se desenhou');
assert.strictEqual((layout.match(/<a href="\/__route__\/manual\.index">/g) || []).length, 2, 'o Manual aparece nos dois cabeçalhos');

assert.strictEqual((layout.match(/aria-label="Novo ticket"/g) || []).length, 2,
    '«Novo ticket» tem de estar nos dois cabeçalhos (telemóvel e ecrã largo), ao lado do Manual');
assert.strictEqual((layout.match(/<a href="\/__route__\/tickets\.index" data-menu="true">Os meus tickets<\/a>/g) || []).length, 2,
    '«Os meus tickets» tem de estar no menu dos dois cabeçalhos');
// Fechada por omissão: a janela não se desenha até alguém carregar no botão.
assert.ok(!layout.includes('role="dialog"'), 'a janela do ticket não pode abrir sozinha');
console.log('  ok - barra de topo: «Novo ticket» ×2 e «Os meus tickets» ×2, janela fechada');

const modal = renderToStaticMarkup(React.createElement(NewTicketModal, { show: true, onClose() {} }));
assert.match(modal, /role="dialog"/, 'a janela aberta é um diálogo');
assert.match(modal, /<option value="problema_plataforma">Problema na plataforma<\/option>/, 'as categorias vêm das props partilhadas');
assert.match(modal, /<option value="tecnico">Acessos e questões técnicas<\/option>/);
assert.match(modal, /Não escreva nomes, NIF ou outros dados de clientes/, 'o aviso de dados de clientes está na janela');
assert.match(modal, /accept="\.pdf,\.jpg,\.jpeg,\.png"/, 'o anexo aceita os formatos que o servidor aceita');
console.log('  ok - janela «Novo ticket»: categorias, aviso de dados de clientes, formatos do anexo');

assert.strictEqual(renderToStaticMarkup(React.createElement(NewTicketModal, { show: false, onClose() {} })), '',
    'fechada, a janela não desenha nada');
console.log('  ok - janela fechada não desenha nada');
