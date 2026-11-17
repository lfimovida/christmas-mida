// LF-100324 — «Apólices em Risco» para quem nunca vê o cliente (Coordenadores,
// ClientContactVisibility::NEVER_ROLES).
//
// O servidor já não manda nome, NIF nem contacto do tomador a estes cargos, e a
// página tem de dizer PORQUÊ. Antes, uma linha em atraso mostrava «Só com atraso
// ou anulação» — enganador, porque a linha JÁ estava em atraso: a razão era o
// cargo, não o estado da apólice. E o nome vazio caía em «Nome não disponível»,
// que sugere que a Real Vida não o mandou.
//
// Assere o HTML REAL da página (o defeito vivia no JSX). O layout autenticado é
// trocado por um que só desenha os filhos: não é ele que aqui se mede.
//
// Correr: `node tests/js/atRiskCoordinatorClientHidden.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { plain } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

globalThis.route = (name) => `/__route__/${name}`;

const dir = bundleDir('atrisk-coord-');
const inertiaStub = join(dir, 'inertia-stub.js');
writeFileSync(inertiaStub, `
import React from 'react';
export const router = { get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: {} });
export const Link = ({ href, children }) => React.createElement('a', { href }, children);
export const Head = () => null;
`);
const layoutStub = join(dir, 'layout-stub.jsx');
writeFileSync(layoutStub, `export default function Layout({ children }) { return children; }`);

const out = join(dir, 'page.mjs');
await build({
    entryPoints: [join(root, 'resources/js/Pages/Reminders/AtRisk.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
    plugins: [{
        name: 'layout-stub',
        setup(b) {
            b.onResolve({ filter: /Layouts\/GenericResponsibilityLayout$/ }, () => ({ path: layoutStub }));
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.svg': 'dataurl', '.png': 'dataurl' },
});

const page = await import(pathToFileURL(out).href);
const AtRisk = page.default;

// Uma linha em atraso, exatamente como o servidor a manda a cada cargo.
const baseRow = {
    policy_id: 7, policy_number: 'AR100324', report: 'overdue', report_label: 'Apólices com atraso de pagamento',
    product: 'Vida Risco', receipts: 1, amount: 1234.56, days_overdue: 45, due_date: '2026-08-01',
    owner_user_id: 3, owner_name: 'Consultor Teste', owner_phone: null, posicao_sdd: null,
};
const coordinatorRow = { ...baseRow, holder_name: null, client_name: null, nif: null, client_phone: null, client_contact_withheld: true, client_identity_hidden: true };
const consultantRow = { ...baseRow, holder_name: 'MARIA TOMADORA QUINTELAX', client_name: 'MARIA TOMADORA QUINTELAX', nif: '245678913', client_phone: null, client_contact_withheld: true };

const render = (row, clientDataHidden) => plain(renderToStaticMarkup(React.createElement(AtRisk, {
    auth: { user: { id: 1, name: 'Teste' } },
    policies: { data: [row], current_page: 1, last_page: 1, total: 1 },
    activeCard: 'overdue',
    clientDataHidden,
})));

test('Coordenador: a linha diz que o cargo não vê o cliente, não «só com atraso»', () => {
    const text = render(coordinatorRow, true);
    // Âncora: a linha foi desenhada.
    assert.ok(text.includes('AR100324'), 'a apólice tem de estar na tabela');
    assert.ok(text.includes(page.ROLE_HIDES_CLIENT), 'falta a frase do cargo');
    assert.ok(text.includes(page.ANONYMOUS_CLIENT), 'falta o rótulo do cliente anónimo');
    assert.ok(!text.includes('Só com atraso ou anulação'), 'a frase do estado não serve a este cargo');
    assert.ok(!text.includes('Nome não disponível'), '«não disponível» sugere que a Real Vida não mandou o nome');
});

test('Consultor: mantém o nome, o NIF e a frase da regra do contacto', () => {
    const text = render(consultantRow, false);
    assert.ok(text.includes('MARIA TOMADORA QUINTELAX'));
    assert.ok(text.includes('245678913'));
    assert.ok(text.includes('Só com atraso ou anulação'));
    assert.ok(!text.includes(page.ROLE_HIDES_CLIENT));
});

test('a pesquisa só oferece o que o servidor pesquisa para o cargo', () => {
    // LF-100353 (review of #651): the role hides OTHER people's clients; the
    // viewer's own book is searchable by name and NIF, and the box says so.
    assert.strictEqual(page.searchPlaceholder(true, true), 'Apólice, consultor ou cliente/NIF da sua carteira...');
    assert.strictEqual(page.searchPlaceholder(false, true), 'Apólice ou cliente/NIF da sua carteira...');
    assert.strictEqual(page.searchPlaceholder(true, false), 'Apólice, cliente, NIF ou consultor...');
    assert.strictEqual(page.searchPlaceholder(false, false), 'Apólice, cliente ou NIF...');
});

// LF-100353 — o Coordenador dono da apólice vê o nome do SEU cliente; o
// contacto continua fora do cargo, e a frase diz só isso (não «não vê o cliente»).
test('Coordenador dono: a linha própria mostra o nome e diz que só o contacto falta', () => {
    const ownRow = { ...consultantRow, client_identity_hidden: false };
    const text = render(ownRow, true);
    assert.ok(text.includes('AR100324'), 'a apólice tem de estar na tabela');
    assert.ok(text.includes('MARIA TOMADORA QUINTELAX'), 'o dono vê o nome do seu cliente');
    assert.ok(text.includes('245678913'));
    assert.ok(!text.includes(page.ANONYMOUS_CLIENT), 'a linha própria não é anónima');
    assert.ok(text.includes(page.ROLE_HIDES_CONTACT), 'falta a frase do contacto');
    assert.ok(!text.includes(page.ROLE_HIDES_CLIENT), '«não vê dados do cliente» contradiz o nome ao lado');
    assert.ok(!text.includes('Só com atraso ou anulação'));
});

test('a decisão da linha segue o servidor; sem o campo, vale o cargo', () => {
    assert.strictEqual(page.rowHidesClient({ client_identity_hidden: false }, true), false);
    assert.strictEqual(page.rowHidesClient({ client_identity_hidden: true }, false), true);
    assert.strictEqual(page.rowHidesClient({}, true), true);
    assert.strictEqual(page.rowHidesClient({}, false), false);
});
