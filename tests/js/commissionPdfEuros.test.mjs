// LF-100430 — o PDF de comissões (Components/Comissoes/pdfGenerator.jsx) mostra
// os euros agrupados e o sinal das devoluções.
//
//   npm run test:js
//
// O teste da função (formatarCurrency.test.mjs) não prova o que sai no PDF: o
// PDF usa a Helvetica de base do @react-pdf/renderer, com codificação WinAnsi,
// e um carácter fora dela (o «−» U+2212 do formatEuros, por exemplo) some do
// documento sem erro nenhum. Por isso aqui gera-se o PDF a sério, com o
// InvoiceDocument do componente, e lê-se o texto com o pdftotext.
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
const PDF_GENERATOR = join(root, 'resources/js/Components/Comissoes/pdfGenerator.jsx');

// O InvoiceDocument não é exportado (o componente só expõe os botões); o
// plugin acrescenta o export ao ficheiro no momento do bundle, sem lhe tocar.
async function loadInvoiceDocument(dir) {
    const out = join(dir, 'pdf.mjs');
    const exposeInvoice = {
        name: 'expose-invoice-document',
        setup(b) {
            b.onLoad({ filter: /Comissoes[\\/]pdfGenerator\.jsx$/ }, () => ({
                contents: readFileSync(PDF_GENERATOR, 'utf8') + '\nexport { InvoiceDocument };\n',
                loader: 'jsx',
                resolveDir: dirname(PDF_GENERATOR),
            }));
        },
    };
    await build({
        entryPoints: [PDF_GENERATOR],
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
        plugins: [exposeInvoice],
    });
    return (await import(pathToFileURL(out).href)).InvoiceDocument;
}

const commission = (over) => ({
    policy_number: 'AP-1', start_date: '2026-08-01', insurance_type: 'Vida', nif: '100000002',
    payment_splitting: 'Mensal', type: 'Exclusivo', status: 'A', total_api: '0',
    charged_base_ammount: 0, charged_complementary_ammount: 0,
    base_commission: 0, complementary_commission: 0, total_commission: 0,
    ...over,
});

// Valores de 4 dígitos (o defeito) e de 6 (a âncora: já agrupavam antes). A
// comissão de uma apólice cancelada vem POSITIVA — o PDF põe-lhe o «-» à frente
// no subtotal «(-) Cancelados Pessoal»; o rappel a devolver é que passa ao
// formatador como negativo (`formatarCurrency(-bonusRefund)`).
const props = {
    groupData: {
        id: 7, month: 8, year: 2026, published: true,
        user: { name: 'Consultor de Teste', role: 'Consultant', agent_code: 'T1', wallet_value: 1250 },
        gross_commission: 1250, retention_fund: 62.5, net_amount: 1187.5,
        insurance_totals: { P: { active_api: 125000, bonus_refund: 1500 } },
    },
    commissions: [
        commission({ policy_number: 'AP-1', charged_base_ammount: 1250, total_api: '125000.00', total_commission: 1250 }),
        commission({ policy_number: 'AP-2', status: 'C', charged_base_ammount: 3400, total_api: '3400.00', total_commission: 2345.6 }),
    ],
};

async function pdfText(docProps = props) {
    const dir = bundleDir('commission-pdf-');
    const InvoiceDocument = await loadInvoiceDocument(dir);
    const { renderToBuffer } = await import('@react-pdf/renderer');
    const file = join(dir, 'recibo.pdf');
    writeFileSync(file, await renderToBuffer(React.createElement(InvoiceDocument, { ...docProps, insuranceTotals: docProps.groupData.insurance_totals })));
    // Espaços (normal, inquebrável) normalizados: o pdftotext não os distingue
    // de forma estável, e o que se afirma é o agrupamento e o sinal.
    return execFileSync('pdftotext', ['-layout', file, '-'], { encoding: 'utf8' }).replace(/[\u00a0\u202f ]+/g, ' ');
}

test('PDF de comissões: milhares de 4 dígitos agrupados, sinal das devoluções visível', async () => {
    const text = await pdfText();
    // Âncora positiva: o PDF tem o recibo e o valor de 6 dígitos (que já
    // agrupava) — senão as ausências abaixo não provavam nada.
    assert.match(text, /Consultor de Teste/);
    assert.match(text, /125 000,00 €/);

    // O defeito: «1250,00 €» sem espaço.
    assert.match(text, /1 250,00 €/);
    assert.doesNotMatch(text, /\b1250,00/);
    assert.match(text, /3 400,00 €/);

    // Negativos. O rappel a devolver é um negativo do formatador: tem de sair
    // com o sinal — com o «\u2212» do formatEuros o sinal SUMIA do PDF (medido:
    // «Rappel a Devolver 1 500,00 €»), porque a Helvetica WinAnsi não o tem.
    assert.match(text, /Rappel a Devolver -1 500,00 €/);
    // O subtotal dos cancelados: o «-» é do JSX, o agrupamento é do formatador.
    assert.match(text, /Cancelados Pessoal -2 345,60 €/);
});

// LF-1599 — «Total de comissão bruta» é a bruta gravada (a do ecrã e da Mida),
// não a soma das linhas: oito linhas de 50,56 € somam 404,48 €, a bruta e o
// líquido gravados são 404,52 €. As devoluções já estão descontadas na bruta
// gravada e aparecem como informação; a soma das linhas fica como subtotal
// da tabela.
test('PDF de comissões: a bruta é a gravada, a soma das linhas é só o subtotal', async () => {
    const lines = Array.from({ length: 8 }, (_, i) => commission({
        policy_number: `AP-${i + 1}`, charged_base_ammount: 100, total_api: '100.00', total_commission: 50.56,
    }));
    const text = await pdfText({
        groupData: {
            id: 249, month: 9, year: 2026, published: true,
            user: { name: 'Consultor de Teste', role: 'Consultant', agent_code: 'T1', wallet_value: 0 },
            gross_commission: 374.52, retention_fund: 0, net_amount: 374.52, commission_refund_total: 30,
            insurance_totals: { P: { active_api: 800 } },
        },
        commissions: [
            ...lines,
            commission({ policy_number: 'AP-C', status: 'C', charged_base_ammount: 100, total_api: '100.00', total_commission: 30 }),
        ],
    });

    assert.match(text, /SUBTOTAL DAS LINHAS ATIVAS .*404,48 €/);
    assert.match(text, /Total de comissão bruta: 374,52 €/);
    assert.match(text, /Comissão a devolver \(já descontada na bruta\): 30,00 €/);
    assert.match(text, /Total Líquido: 374,52 €/);
    assert.doesNotMatch(text, /TOTAL COMISSÃO BRUTA/);
    // The few cents between the rounded lines and the stored gross get their
    // own line, so the page adds up: 404,48 − 30,00 + 0,04 = 374,52.
    assert.match(text, /Arredondamentos \(já incluídos na bruta\): \+0,04 €/);
});

// LF-1599 (validation) — when the lines, the refunds and the rappel to return
// already add up to the stored gross, there is no rounding line; a gap of 1 €
// or more is never labelled as rounding.
test('PDF de comissões: sem linha de arredondamentos quando as contas já fecham', async () => {
    const base = {
        user: { name: 'Consultor de Teste', role: 'Consultant', agent_code: 'T1', wallet_value: 0 },
        retention_fund: 13.21, published: true, commission_refund_total: 142.39,
        insurance_totals: { P: { active_api: 2138.04, bonus_receivable: 250, bonus_refund: 100 } },
    };
    const commissions = [
        commission({ policy_number: 'AP-1', charged_base_ammount: 178.17, total_api: '2138.04', total_commission: 256.56 }),
        commission({ policy_number: 'AP-C', status: 'C', charged_base_ammount: 76.54, total_api: '918.48', total_commission: 142.39 }),
    ];

    // 256,56 + 250,00 rappel − 142,39 − 100,00 = 264,17: closes exactly.
    const exact = await pdfText({ groupData: { ...base, id: 206, month: 6, year: 2026, gross_commission: 264.17, net_amount: 250.96 }, commissions });
    assert.match(exact, /SUBTOTAL DAS LINHAS ATIVAS .*506,56 €/);
    assert.match(exact, /Total de comissão bruta: 264,17 €/);
    assert.match(exact, /Rappel a devolver \(já descontado na bruta\): 100,00 €/);
    assert.doesNotMatch(exact, /Arredondamentos/);

    // A 40 € gap is not rounding: no line claims it is.
    const far = await pdfText({ groupData: { ...base, id: 207, month: 6, year: 2026, gross_commission: 304.17, net_amount: 290.96 }, commissions });
    assert.match(far, /Total de comissão bruta: 304,17 €/);
    assert.doesNotMatch(far, /Arredondamentos/);
});
