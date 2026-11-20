// LF-100982 — auditoria de testes, ronda 14: o PDF do mapa de simulações
// (Components/ProcessManagement/SimulationMapPdfGenerator.jsx) que segue para o
// cliente com o relatório. Os valores vêm do simBuildView (simulationMap.test);
// este ficheiro prova o que o PDF faz com eles: o layout de transferência, os
// totais, as notas que viajam com os números, todos os cenários, o cabeçalho.
// Nenhum teste gerava este PDF: 16 alterações à mão no gerador passavam todas
// (/root/Shared/lf-team/audit14/mutants14.py). Só dados sintéticos.
//
//   npm run test:js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import React from 'react';
import { build } from 'esbuild';
import { bundleDir } from './bundleDir.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const GENERATOR = join(root, 'resources/js/Components/ProcessManagement/SimulationMapPdfGenerator.jsx');

// O SimulationMapDocument não é exportado: o plugin acrescenta o export no
// bundle. O hook usa o Inertia, o toast e o file-saver, que aqui não fazem
// nada: ficam como módulos vazios.
let mapDocument;
async function loadDocument() {
    if (mapDocument) return mapDocument;
    const out = join(bundleDir('simulation-map-pdf-'), 'map.mjs');
    await build({
        entryPoints: [GENERATOR],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        external: ['react', 'react-dom', 'react/jsx-runtime', '@react-pdf/renderer'],
        banner: { js: "import { createRequire as __cr } from 'node:module'; const require = __cr(import.meta.url);" },
        define: { 'import.meta.env': '{}' },
        alias: { '@': join(root, 'resources/js') },
        loader: { '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl' },
        plugins: [{
            name: 'expose-map-document',
            setup(b) {
                b.onResolve({ filter: /^(@inertiajs\/react|file-saver|@\/Components\/toast)$/ }, (a) => ({ path: a.path, namespace: 'stub' }));
                b.onLoad({ filter: /.*/, namespace: 'stub' }, () => ({
                    contents: 'export const usePage = () => ({ props: {} }); export const saveAs = () => {}; export const handleToast = () => {};',
                    loader: 'js',
                }));
                b.onLoad({ filter: /SimulationMapPdfGenerator\.jsx$/ }, () => ({
                    contents: readFileSync(GENERATOR, 'utf8') + '\nexport { SimulationMapDocument };\n',
                    loader: 'jsx',
                    resolveDir: dirname(GENERATOR),
                }));
            },
        }],
    });
    mapDocument = (await import(pathToFileURL(out).href)).SimulationMapDocument;
    return mapDocument;
}

async function pdfText(props) {
    const SimulationMapDocument = await loadDocument();
    const { renderToBuffer } = await import('@react-pdf/renderer');
    const file = join(bundleDir('simulation-map-pdf-out-'), 'mapa.pdf');
    writeFileSync(file, await renderToBuffer(React.createElement(SimulationMapDocument, props)));
    return execFileSync('pdftotext', ['-layout', file, '-'], { encoding: 'utf8' }).replace(/[   ]+/g, ' ');
}

const today = () => {
    const d = new Date();
    return `${String(d.getDate()).padStart(2, '0')}-${String(d.getMonth() + 1).padStart(2, '0')}-${d.getFullYear()}`;
};

const view = (over = {}) => ({
    key: 'mensal',
    title: 'Mensal',
    banks: ['CGD', 'Novo Banco'],
    expenseRows: [{ label: 'Prestação', values: ['512,30 €', '498,10 €'] }],
    totalRow: ['612,30 €', ''],
    rateRows: [{ label: 'TAEG', values: ['3,9 %', '4,1 %'] }],
    ...over,
});

test('mapa: cabeçalho, pílulas, totais, taxas, notas e rodapé que seguem para o cliente', async () => {
    const text = await pdfText({
        processNumber: '5002', clientName: 'Cliente de Teste', financingType: 'Crédito Habitação',
        loanAmount: '150 000,00 €', footerLegal: 'Intermediário de crédito de teste n.º 0000.',
        scenarios: [{
            label: 'Taxa fixa',
            views: [view({ incompleteNote: 'Total incompleto: falta a FINE do Novo Banco.', caveat: 'Assume a prestação inicial até ao fim.' })],
        }],
    });

    assert.match(text, /Processo N° GC 5002/);
    assert.match(text, new RegExp(`${today()}`), 'a data do dia, mês a contar de 1');
    assert.match(text, /# Crédito Habitação/, 'o tipo de financiamento no título');
    assert.match(text, /Taxa fixa/, 'a pílula do cenário');
    assert.match(text, /Número do Processo: 5002/);
    assert.match(text, /Nome Completo: Cliente de Teste/);
    assert.match(text, /Valor em dívida: 150 000,00 €/);
    assert.match(text, /Prestação 512,30 € 498,10 €/);
    assert.match(text, /Despesas Totais 612,30 € -/, 'sem `totalRows`, a linha «Despesas Totais»; um total vazio sai «-»');
    assert.match(text, /TAEG 3,9 % 4,1 %/);
    assert.match(text, /Total incompleto: falta a FINE do Novo Banco\./);
    assert.match(text, /Assume a prestação inicial até ao fim\./);
    assert.match(text, /Intermediário de crédito de teste n\.º 0000\./);
    assert.match(text, /\b1\/1\b/, 'página N de total');
});

test('mapa: transferência — o empréstimo atual numa tabela à parte, nunca como mais uma oferta', async () => {
    const text = await pdfText({
        processId: 77, financingType: 'Transferência',
        scenarios: [{ label: null, views: [view({ banks: ['BCP ATUAL', 'CGD'], totalRow: ['700,00 €', '650,00 €'], expenseRows: [{ label: 'Prestação', values: ['600,00 €', '560,00 €'] }] })] }],
    });

    assert.match(text, /Processo N° GC 77/, 'sem número de processo, o id');
    assert.match(text, /Banco Atual/);
    assert.match(text, /Multiopções/);
    assert.equal(text.match(/BCP ATUAL/g)?.length, 1, 'o banco atual só na sua tabela');
    assert.doesNotMatch(text, /Valor em dívida/, 'sem montante, sem pílula');
});

test('mapa: todos os cenários preenchidos, cada vista numa página', async () => {
    const text = await pdfText({
        processNumber: '5003', financingType: 'Crédito Habitação',
        scenarios: [
            { label: 'Taxa fixa', views: [view()] },
            { label: 'Taxa variável', views: [view({ title: 'Anual' })] },
        ],
    });

    assert.match(text, /Taxa fixa/);
    assert.match(text, /Taxa variável/);
    assert.match(text, /\b1\/2\b/);
    assert.match(text, /\b2\/2\b/);
});
