// LF-100946 (follow-up da revisão de t3z) — o PDF da simulação do seguro de vida
// (Components/ProcessManagement/InsurancePdfGenerator.jsx) não parte nomes com hífen.
//
//   npm run test:js
//
// O @react-pdf/renderer hifeniza com regras inglesas: um nome de cliente longo saía
// «Albuquerque de Vascon-» / «celos e Sousa» e um banco longo «Caixa de Crédito
// Agríco-» / «la». Gera-se o PDF a sério e lê-se o texto com o pdftotext.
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
const GENERATOR = join(root, 'resources/js/Components/ProcessManagement/InsurancePdfGenerator.jsx');

// O InsuranceSimulationDocument não é exportado; o plugin acrescenta o export no bundle.
async function loadDocument(dir) {
    const out = join(dir, 'insurance.mjs');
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
        plugins: [{
            name: 'expose-insurance-document',
            setup(b) {
                b.onLoad({ filter: /InsurancePdfGenerator\.jsx$/ }, () => ({
                    contents: readFileSync(GENERATOR, 'utf8') + '\nexport { InsuranceSimulationDocument };\n',
                    loader: 'jsx',
                    resolveDir: dirname(GENERATOR),
                }));
            },
        }],
    });
    return (await import(pathToFileURL(out).href)).InsuranceSimulationDocument;
}

test('PDF do seguro de vida: nome do cliente e bancos longos partem entre palavras, sem hífen', async () => {
    const dir = bundleDir('insurance-pdf-');
    const Doc = await loadDocument(dir);
    const { renderToBuffer } = await import('@react-pdf/renderer');
    const file = join(dir, 'seguro.pdf');
    const banks = ['Caixa de Crédito Agrícola Mútuo do Vale do Douro Norte', 'Santander'];
    writeFileSync(file, await renderToBuffer(React.createElement(Doc, {
        processNumber: 'LFS.11.042',
        clientName: 'Maria da Conceição Fernandes Albuquerque de Vasconcelos e Sousa',
        scenarioLabel: 'Cenário 1 — Compra 30 anos',
        rows: banks.map((bank) => ({ bank, capital: '150 000 €', duracao: '30 anos', premio: '23,40 €/mês' })),
    })));
    const text = execFileSync('pdftotext', ['-layout', file, '-'], { encoding: 'utf8' });

    // Âncoras: o nome é longo o bastante para partir (senão a ausência do hífen não prova nada).
    assert.match(text, /Cliente: Maria da Conceição/);
    assert.doesNotMatch(text, /Cliente: Maria da Conceição Fernandes Albuquerque de Vasconcelos e Sousa/, 'o nome devia partir em duas linhas');
    assert.match(text, /Vasconcelos e Sousa/);
    assert.match(text, /Agrícola/);
    // O defeito: sílaba seguida de «-» no fim de um bocado de linha.
    assert.doesNotMatch(text, /Vascon-/);
    assert.doesNotMatch(text, /Agríco-/);
    assert.doesNotMatch(text, /\p{Ll}-(\s{2,}|\n)/u);
});
