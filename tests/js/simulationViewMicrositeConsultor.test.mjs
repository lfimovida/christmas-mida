// LF-100331 — a vista de simulação do staff (Simulations/View.jsx) mostrava o
// slug do microsite (form_data.consultor) como um campo do cliente:
// «Consultor: utilizador-12». O servidor passa a tirar o slug do form_data e a
// mandar o NOME do consultor em micrositeConsultorName; a página mostra-o numa
// linha própria, fora de «Dados do Formulário», e nada quando é null.
//
// Testa-se a página real, renderizada.
//
// Correr: `node tests/js/simulationViewMicrositeConsultor.test.mjs`.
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
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`;
const LAYOUT_STUB = `
import React from 'react';
export default function Layout({ children }) { return React.createElement('main', null, children); }
`;

globalThis.route = (name) => '/__route__/' + name;

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'simview-'));
const stub = (name, src) => { const p = join(dir, `${name}.js`); writeFileSync(p, src); return p; };
const inertia = stub('inertia', INERTIA_STUB);
const layout = stub('layout', LAYOUT_STUB);

const out = join(dir, 'view.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Pages/Simulations/View.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertia },
    plugins: [{
        name: 'stubs',
        setup(b) {
            b.onResolve({ filter: /Layouts\/AuthenticatedLayout$/ }, () => ({ path: layout }));
        },
    }],
    loader: { '.jsx': 'jsx', '.js': 'jsx' },
});

const { default: SimulationView } = await import(pathToFileURL(out).href);

const simulation = {
    simulation_type: 'vp',
    created_at: '2026-09-23T10:00:00Z',
    is_public: true,
    form_data: { capital: 150000, profissao: 'Enfermeira' },
    api_response: {},
};
const render = (props) => renderToStaticMarkup(
    React.createElement(SimulationView, { auth: { user: {} }, simulation, ...props }),
);

// Com o nome: a linha própria aparece, ANTES dos dados do formulário.
const withName = render({ micrositeConsultorName: 'Ana Ribeiro', micrositeConsultorActive: true });
assert.match(withName, /Profissao:/, 'âncora: os campos do cliente continuam a desenhar-se');
assert.match(withName, />Consultor do microsite</, 'a linha do consultor do microsite aparece');
assert.match(withName, />Ana Ribeiro</, 'o nome, não o slug');
const consultorAt = withName.indexOf('Consultor do microsite');
const formAt = withName.indexOf('Dados do Formulário');
assert.ok(formAt > 0 && consultorAt < formAt, 'fora da lista de campos do cliente (antes dela)');
assert.doesNotMatch(withName, /já não é consultor/, 'activo: sem a marca de saída');
console.log('  ok - com nome: «Consultor do microsite: Ana Ribeiro», fora dos dados do cliente');

// Revisão do #403: quem saiu da venda continua a aparecer (registo interno),
// marcado como já não consultor.
const left = render({ micrositeConsultorName: 'Rui Esteves', micrositeConsultorActive: false });
assert.match(left, />Consultor do microsite</, 'âncora: a linha aparece');
assert.match(left, /Rui Esteves/, 'o nome histórico');
assert.match(left, /\(já não é consultor\)/, 'marcado como já não consultor');
console.log('  ok - saiu da venda: «Rui Esteves (já não é consultor)»');

// Sem nome (sem slug, slug inválido, inactivo): nenhuma linha.
for (const props of [{ micrositeConsultorName: null }, {}]) {
    const html = render(props);
    assert.match(html, /Profissao:/, 'âncora: a página desenha-se');
    assert.doesNotMatch(html, /Consultor do microsite/, 'sem nome, sem linha');
}
console.log('  ok - sem nome: nenhuma linha de consultor');
