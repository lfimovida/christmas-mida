import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { test } from 'node:test';
import React from 'react';
import { renderToBuffer } from '@react-pdf/renderer';
import { transform } from 'esbuild';
import { bundleDir } from './bundleDir.mjs';

const sourcePath = fileURLToPath(new URL(
    '../../resources/js/Components/ProcessManagement/InsurancePdfGenerator.jsx',
    import.meta.url,
));
const logo = readFileSync(new URL('../../public/img/logo.png', import.meta.url));
const clientName = 'Maria da Conceição Fernandes Albuquerque de Vasconcelos e Sousa';

test('PDF do seguro de vida só cria outra página se houver conteúdo para além do rodapé', async (t) => {
    const modulePath = join(bundleDir('insurance-pdf-pagination-'), 'insurance.mjs');
    const source = readFileSync(sourcePath, 'utf8');
    const { code } = await transform(source + '\nexport { InsuranceSimulationDocument };', {
        loader: 'jsx',
        format: 'esm',
    });
    writeFileSync(modulePath, code);
    const { InsuranceSimulationDocument } = await import(pathToFileURL(modulePath).href);

    for (const bankCount of [3, 12, 30]) {
        await t.test(`${bankCount} bancos`, async () => {
            const rows = Array.from({ length: bankCount }, (_, index) => ({
                bank: `${index < 7 ? 'Banco Internacional de Crédito' : 'Banco Internacional'} ${index + 1}`,
                capital: '150 000 €',
                duracao: '360',
                premio: '25,00 €',
            }));
            const pdf = await renderToBuffer(React.createElement(InsuranceSimulationDocument, {
                processNumber: '5002',
                clientName,
                scenarioLabel: 'Taxa mista a 3 anos',
                coveragesLabel: 'Morte, Invalidez Absoluta e Definitiva, Invalidez Total e Permanente 60% e Doenças Graves — capital atualizado com o empréstimo',
                rows,
                logoUrl: logo,
            }));
            const text = execFileSync('pdftotext', ['-layout', '-', '-'], {
                input: pdf,
                encoding: 'utf8',
            });
            const pages = text.split('\f').filter((page) => page.trim());

            if (bankCount < 30) {
                assert.equal(pages.length, 1);
            } else {
                assert.ok(pages.length > 1, 'O conteúdo deve poder continuar noutra página');
            }

            assert.doesNotMatch(pages[0], new RegExp(`Cliente: ${clientName}`));
            assert.match(pages[0], /Cliente: Maria da Conceição/);
            assert.equal((text.match(/150 000 €/g) ?? []).length, bankCount);
            assert.match(pages.at(-1), /Valores meramente indicativos/);
            assert.ok(pages.every((page) => page.includes('Documento gerado em')));
        });
    }
});
