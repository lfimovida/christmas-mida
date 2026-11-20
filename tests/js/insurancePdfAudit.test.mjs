// LF-100982 — auditoria de testes, ronda 14: o PDF da simulação do Seguro de
// Vida (Components/ProcessManagement/InsurancePdfGenerator.jsx), anexado ao
// relatório do cliente. Nenhum teste o gerava: 10 alterações à mão no gerador
// passavam todas (/root/Shared/lf-team/audit14/mutants14.py). Só dados
// sintéticos.
//
//   npm run test:js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { build } from 'esbuild';
import { bundleDir } from './bundleDir.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const GENERATOR = join(root, 'resources/js/Components/ProcessManagement/InsurancePdfGenerator.jsx');

// No browser o logótipo vem de /img/logo.png; em node não há servidor, por isso
// o bundle troca-o por «sem logótipo» (o próprio documento desenha o texto).
let generator;
async function loadGenerator() {
    if (generator) return generator;
    const out = join(bundleDir('insurance-pdf-'), 'insurance.mjs');
    await build({
        entryPoints: [GENERATOR],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        external: ['react', 'react-dom', 'react/jsx-runtime', '@react-pdf/renderer'],
        plugins: [{
            name: 'no-logo',
            setup(b) {
                b.onLoad({ filter: /InsurancePdfGenerator\.jsx$/ }, () => {
                    const src = readFileSync(GENERATOR, 'utf8');
                    assert.equal(src.split('logoUrl="/img/logo.png"').length, 2, 'o logótipo mudou de sítio: rever o teste');
                    return { contents: src.replace('logoUrl="/img/logo.png"', 'logoUrl={null}'), loader: 'jsx', resolveDir: dirname(GENERATOR) };
                });
            },
        }],
    });
    generator = await import(pathToFileURL(out).href);
    return generator;
}

async function pdfText(args) {
    const { buildInsurancePdfBlob } = await loadGenerator();
    const blob = await buildInsurancePdfBlob(args);
    assert.ok(blob, 'com linhas há sempre PDF');
    const file = join(bundleDir('insurance-pdf-out-'), 'seguro.pdf');
    writeFileSync(file, Buffer.from(await blob.arrayBuffer()));
    return execFileSync('pdftotext', ['-layout', file, '-'], { encoding: 'utf8' }).replace(/[   ]+/g, ' ');
}

const today = () => {
    const d = new Date();
    return `${String(d.getDate()).padStart(2, '0')}-${String(d.getMonth() + 1).padStart(2, '0')}-${d.getFullYear()}`;
};

test('seguro: cliente, processo, cenário, data, uma linha por banco e as coberturas', async () => {
    const text = await pdfText({
        processNumber: '5002', clientName: 'Cliente de Teste', scenarioLabel: 'Tx Mista 3 Anos',
        coveragesLabel: 'Morte e Invalidez',
        rows: [
            { bank: 'CGD', capital: '150 000,00 €', duracao: '40 anos', premio: '21,35 €' },
            { bank: 'Novo Banco', capital: '148 000,00 €', duracao: '35 anos', premio: '19,80 €' },
        ],
    });

    assert.match(text, /SIMULAÇÃO DO SEGURO DE VIDA/);
    assert.match(text, /Cliente: Cliente de Teste/);
    assert.match(text, /Processo N° GC 5002/);
    assert.match(text, /Cenário: Tx Mista 3 Anos/);
    assert.match(text, new RegExp(`Data: ${today()}`), 'a data do dia, mês a contar de 1');
    assert.match(text, /CGD 150 000,00 € 40 anos 21,35 €/);
    assert.match(text, /Novo Banco 148 000,00 € 35 anos 19,80 €/, 'todas as linhas, não só a primeira');
    assert.match(text, /coberturas: Morte e Invalidez/);
});

test('seguro: sem linhas não há PDF (o email não promete o anexo)', async () => {
    const { buildInsurancePdfBlob } = await loadGenerator();
    assert.equal(await buildInsurancePdfBlob({ clientName: 'Cliente de Teste', rows: [] }), null);
});

test('seguro: nome do ficheiro no padrão das GCs — sem acentos nem espaços, capital inteiro', async () => {
    const { insurancePdfFilename } = await loadGenerator();
    assert.equal(
        insurancePdfFilename({ clientName: 'Paula Biléu da Silva', scenarioLabel: 'Tx Mista 3 Anos', capital: 100000.4 }),
        'PaulaBileudaSilva_SeguroVida_TxMista3Anos_100000.pdf',
    );
    assert.equal(insurancePdfFilename({ clientName: 'Ana', scenarioLabel: '', capital: 0 }), 'Ana_SeguroVida.pdf');
});
