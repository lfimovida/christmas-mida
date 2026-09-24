// LF-100294 — a saudação do topo («Olá …») não pode transformar o nome de um
// colaborador no de outro.
//
// O formato é primeiro nome + inicial do último nome («Ana Matos» → «Ana M.»).
// O defeito: o último token era sempre abreviado, também quando é um número,
// e «Utilizador 20» saía «Utilizador 2.», que é o nome de outra conta. Com
// «Utilizador 1» o defeito é invisível («Utilizador 1.»), e foi assim que
// sobreviveu. Por isso os casos abaixo usam nomes cujo último carácter importa.
//
// Testa-se através do layout real (AuthenticatedLayout.jsx, o da página
// inicial), onde vive o formatUserName — é a string que o colaborador vê.
//
// Correr: `node tests/js/greetingName.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// --- O layout real ---------------------------------------------------------

const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: { unreadNotificationsCount: 0 } });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`;
const NULL_STUB = `export default function Nothing() { return null; }`;
const DROPDOWN_STUB = `
import React from 'react';
const Pass = ({ children }) => React.createElement(React.Fragment, null, children);
const Dropdown = Pass;
Dropdown.Trigger = Pass;
Dropdown.Content = () => null;
Dropdown.Link = () => null;
export default Dropdown;
`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { location: { search: '', pathname: '/', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'greeting-'));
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

const greetingOf = (name) => {
    const html = renderToStaticMarkup(React.createElement(AuthenticatedLayout, { user: { name, roles: [] }, news: false }, null));
    const m = html.match(/>Olá ([^<]*)</);
    assert.ok(m, `a saudação «Olá …» não foi encontrada no layout para ${name}`);
    return m[1];
};

// Âncora positiva: o formato abreviado continua para nomes reais.
assert.strictEqual(greetingOf('Ana Matos'), 'Ana M.', 'um nome real abrevia-se para primeiro nome + inicial');
assert.strictEqual(greetingOf('Francisco Barbosa Dias'), 'Francisco D.', 'a inicial é a do ÚLTIMO nome');
assert.strictEqual(greetingOf('Élio Órfão'), 'Élio Ó.', 'iniciais acentuadas contam como letra');
assert.strictEqual(greetingOf('Matos'), 'Matos', 'um só nome sai inteiro, sem ponto');

// Revisão (LF-100294): fora do token não alfabético, o formato é o de main,
// caso a caso. «Francisco B.» é o que o CEO vê hoje em prod: não muda.
assert.strictEqual(greetingOf('Francisco Barbosa'), 'Francisco B.', 'âncora: o CEO continua «Francisco B.»');
assert.strictEqual(greetingOf('Maria da Silva'), 'Maria S.', 'a partícula do meio não conta: inicial do último nome');
assert.strictEqual(greetingOf('José Luís'), 'José L.', 'dois nomes próprios: o segundo abrevia-se como em main');
assert.strictEqual(greetingOf('Mário Sá-Carneiro'), 'Mário S.', 'apelido com hífen e acento: só a inicial');
assert.strictEqual(greetingOf('Ana  Matos'), 'Ana M.', 'dois espaços seguidos não mudam o resultado');
assert.strictEqual(greetingOf('  Ana Matos  '), 'Ana M.', 'espaços nas pontas são ignorados');
assert.strictEqual(greetingOf(''), '', 'nome vazio: saudação sem nome, sem rebentar');
assert.strictEqual(greetingOf(null), '', 'nome null: saudação sem nome, sem rebentar');

// O defeito: um último token numérico sai inteiro, não «abreviado».
assert.strictEqual(greetingOf('Utilizador 20'), 'Utilizador 20',
    '«Utilizador 20» não pode sair «Utilizador 2.» — esse é o nome de outra conta');
assert.strictEqual(greetingOf('Utilizador 7'), 'Utilizador 7', 'um dígito só também sai sem ponto');

console.log('  ok - greetingName (Ana Matos → Ana M.; Utilizador 20 inteiro)');
