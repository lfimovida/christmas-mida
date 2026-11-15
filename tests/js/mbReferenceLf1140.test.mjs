// LF-1140 — a referência Multibanco nos ecrãs onde o consultor (e a direção
// financeira) a vão buscar para passar ao cliente: a tabela «Apólices em risco»,
// a ficha da apólice e a dívida de cancelados (MbReceiptsTable).
//
// Assere o HTML REAL (a página e o componente partilhado): uma referência com
// par completo aparece agrupada como no talão; sem par, «Sem referência MB» —
// nunca zeros nem uma célula vazia. Valores inventados.
//
// Correr: `node tests/js/mbReferenceLf1140.test.mjs`.
import assert from 'node:assert';
import { test } from 'node:test';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { plain, loadModule } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

globalThis.route = (name) => `/__route__/${name}`;

const dir = bundleDir('mb-1140-');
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

const AtRisk = (await import(pathToFileURL(out).href)).default;
const mb = await loadModule('Components/MbReference.jsx');
const MbReceiptsTable = (await loadModule('Components/MbReceiptsTable.jsx')).default;

const baseRow = {
    policy_id: 7, policy_number: 'AR114001', report: 'pending_cancellation', report_label: 'Apólices em processo de anulação',
    product: 'Vida Teste', receipts: 1, amount: 42.1, days_overdue: 35, due_date: '2026-02-01',
    owner_user_id: 3, owner_name: 'Consultor Teste', owner_phone: null, posicao_sdd: null,
    holder_name: 'CLIENTE INVENTADO', client_name: 'CLIENTE INVENTADO', nif: '999999990', client_phone: null,
    client_contact_withheld: true,
};

const renderAtRisk = (row, activeCard = 'pending_cancellation') => plain(renderToStaticMarkup(React.createElement(AtRisk, {
    auth: { user: { id: 1, name: 'Teste' } },
    policies: { data: [row], current_page: 1, last_page: 1, total: 1 },
    activeCard,
})));

test('Apólices em risco: o par completo aparece, agrupado como no talão', () => {
    const text = renderAtRisk({ ...baseRow, entity_mb: '12345', reference_mb: '987654321' });
    assert.ok(text.includes('AR114001'), 'âncora: a linha foi desenhada');
    assert.ok(text.includes('Referência MB'), 'falta a coluna');
    assert.ok(text.includes('12345'), 'falta a entidade');
    assert.ok(text.includes('987 654 321'), 'falta a referência agrupada');
    assert.ok(!text.includes(mb.NO_MB_REFERENCE));
});

test('Apólices em risco: sem par diz «Sem referência MB»', () => {
    for (const pair of [{ entity_mb: null, reference_mb: null }, { entity_mb: '12345', reference_mb: null }, { entity_mb: null, reference_mb: '987654321' }]) {
        const text = renderAtRisk({ ...baseRow, ...pair });
        assert.ok(text.includes('AR114001'), 'âncora');
        assert.ok(text.includes(mb.NO_MB_REFERENCE), `falta «Sem referência MB» para ${JSON.stringify(pair)}`);
        assert.ok(!text.includes('987 654 321'), 'meio par não se mostra');
    }
});

test('Recibos cobrados: sem coluna de referência (nada a pagar)', () => {
    const text = renderAtRisk({ ...baseRow, report: 'paid', entity_mb: '12345', reference_mb: '987654321' }, 'paid');
    assert.ok(text.includes('AR114001'), 'âncora');
    assert.ok(!text.includes('Referência MB'));
    assert.ok(!text.includes('987 654 321'));
});

test('formatMbReference agrupa de três em três', () => {
    assert.strictEqual(mb.formatMbReference('987654321'), '987 654 321');
    assert.strictEqual(mb.formatMbReference('087654321'), '087 654 321');
    assert.strictEqual(mb.hasMbReference('12345', ''), false);
    assert.strictEqual(mb.hasMbReference('12345', '987654321'), true);
});

test('MbReceiptsTable: um recibo por linha, com «Sem referência MB» no SDD', () => {
    const rows = [
        { receipt_number: 'R-MB', report: 'cancelled', report_label: 'Recibos anulados', amount: 42.1, due_date: '2026-02-01', entity_mb: '12345', reference_mb: '987654321', policy_number: '07/114003', holder_name: 'CLIENTE INVENTADO' },
        { receipt_number: 'R-SDD', report: 'pending_cancellation', report_label: 'Apólices em processo de anulação', amount: 10, due_date: '2026-03-01', entity_mb: null, reference_mb: null, policy_number: '07/114003', holder_name: 'CLIENTE INVENTADO' },
    ];
    const text = plain(renderToStaticMarkup(React.createElement(MbReceiptsTable, { rows, showPolicy: true })));
    assert.ok(text.includes('R-MB') && text.includes('R-SDD'));
    assert.ok(text.includes('987 654 321'));
    assert.ok(text.includes(mb.NO_MB_REFERENCE));
    assert.ok(text.includes('01/02/2026'), 'data dd/mm/aaaa');
    assert.ok(text.includes('07/114003'), 'a apólice aparece com showPolicy');

    const single = plain(renderToStaticMarkup(React.createElement(MbReceiptsTable, { rows, showPolicy: false })));
    assert.ok(!single.includes('07/114003'), 'na ficha da apólice não se repete o número');
});

test('MbReceiptsTable: vazio diz porquê', () => {
    const text = plain(renderToStaticMarkup(React.createElement(MbReceiptsTable, { rows: [], emptyText: 'Nada por pagar.' })));
    assert.ok(text.includes('Nada por pagar.'));
});
