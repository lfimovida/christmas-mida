// LF-100982 — auditoria de testes, ronda 14: o recibo de comissões em PDF
// (Components/Comissoes/pdfGenerator.jsx) que o consultor recebe todos os meses.
// O commissionPdfEuros.test.mjs prova o formato dos euros e a bruta gravada;
// com ele sozinho, 58 de 59 alterações à mão no gerador passavam
// (/root/Shared/lf-team/audit14/mutants14.py). Aqui gera-se o PDF a sério e
// lê-se o texto com o pdftotext: o que o consultor vê, linha a linha.
// Só dados sintéticos.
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
const PDF_GENERATOR = join(root, 'resources/js/Components/Comissoes/pdfGenerator.jsx');

// O InvoiceDocument não é exportado: o plugin acrescenta o export no bundle,
// sem tocar no ficheiro (o mesmo truque do commissionPdfEuros).
let invoiceDocument;
async function loadInvoiceDocument() {
    if (invoiceDocument) return invoiceDocument;
    const dir = bundleDir('commission-pdf-audit-');
    const out = join(dir, 'pdf.mjs');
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
        plugins: [{
            name: 'expose-invoice-document',
            setup(b) {
                b.onLoad({ filter: /Comissoes[\\/]pdfGenerator\.jsx$/ }, () => ({
                    contents: readFileSync(PDF_GENERATOR, 'utf8') + '\nexport { InvoiceDocument };\n',
                    loader: 'jsx',
                    resolveDir: dirname(PDF_GENERATOR),
                }));
            },
        }],
    });
    invoiceDocument = (await import(pathToFileURL(out).href)).InvoiceDocument;
    return invoiceDocument;
}

async function pdfText(props) {
    const InvoiceDocument = await loadInvoiceDocument();
    const { renderToBuffer } = await import('@react-pdf/renderer');
    const file = join(bundleDir('commission-pdf-audit-out-'), 'recibo.pdf');
    writeFileSync(file, await renderToBuffer(React.createElement(InvoiceDocument, {
        insuranceTotals: props.groupData.insurance_totals, ...props,
    })));
    return execFileSync('pdftotext', ['-layout', file, '-'], { encoding: 'utf8' }).replace(/[\u00a0\u202f ]+/g, ' ');
}

const commission = (over) => ({
    policy_number: 'AP-1', start_date: '2026-02-01', insurance_type: 'Vida', nif: '100000002',
    payment_splitting: 'Mensal', type: 'Exclusivo', status: 'A', total_api: '0',
    charged_base_ammount: 0, charged_complementary_ammount: 0,
    base_commission: 0, complementary_commission: 0, total_commission: 0,
    ...over,
});

// Um recibo com tudo: produção pessoal (uma linha sem valor cobrado mas com
// comissão), equipa, carteira, canceladas das três, uma apólice excluída,
// rappel vindo do balde da carteira, royals, dívida, ajustes. Contas:
//   linhas ativas = 67 pessoal + 30 equipa + 10 carteira + 40 financ. + 15 royal + 20 rappel = 182
//   a devolver (sem a carteira) = 5 + 4 = 9; bruta gravada 173,40 → arredondamento +0,40
const fullReceipt = {
    groupData: {
        id: 7, month: 2, year: 2026, published: true,
        consultor_name: 'Nome Antigo',
        user: { role: 'TeamDirector', agent_code: 'T1', wallet_value: 0 },
        gross_commission: 173.4, net_amount: 170,
        retention_fund_total: 120, retention_fund_cap: 500, retention_fund_remaining: 380,
        cancellation_debt_created: 100, cancellation_debt_deducted: 30, debt_balance: 70,
        adjustments: [{ description: 'Bónus de campanha', amount: 12.5 }, { description: 'Acerto', amount: -3 }],
        adjustments_total: 9.5,
        insurance_totals: { P: { active_api: 1300 }, WP: { bonus_receivable: 20 } },
    },
    commissions: [
        commission({ policy_number: 'AP-1', charged_base_ammount: 100, total_api: '1200.00', total_commission: 60 }),
        commission({ policy_number: 'AP-Z', charged_base_ammount: 0, total_api: '0', total_commission: 7 }),
        commission({ policy_number: 'AP-PC', status: 'C', charged_base_ammount: 40, total_api: '480.00', total_commission: 5 }),
        commission({ policy_number: 'AP-T', type: 'Ligado', charged_base_ammount: 200, total_api: '2400.00', total_commission: 30 }),
        commission({ policy_number: 'AP-TC', type: 'Ligado', status: 'C', charged_base_ammount: 20, total_api: '240.00', total_commission: 4 }),
        commission({ policy_number: 'AP-W', type: 'Personal Wallet', charged_base_ammount: 50, total_api: '600.00', total_commission: 10 }),
        commission({ policy_number: 'AP-WC', type: 'Personal Wallet', status: 'C', charged_base_ammount: 25, total_api: '300.00', total_commission: 3 }),
        commission({ policy_number: 'AP-X', excluded_at: '2026-02-10', charged_base_ammount: 999, total_api: '99999.00', total_commission: 999 }),
    ],
    fundings: [{ type: 'Exclusivo', number: 'LFS.02.001', deed_amount: 100000, commission_rate: 0.0004, commission: 40 }],
    fundingTotals: { Exclusivo: { royal_receivable: 15 } },
};

test('recibo: cabeçalho do mês da comissão, número com 3 dígitos, nome e cargo do consultor', async () => {
    const text = await pdfText(fullReceipt);

    assert.match(text, /FATURA/);
    assert.match(text, /#007/, 'número da fatura com zeros à esquerda');
    assert.match(text, /Fevereiro, 2026/, 'o mês da comissão, não o seguinte');
    assert.match(text, /Nome Antigo/, 'sem utilizador, o nome gravado no grupo');
    assert.match(text, /Diretor\(a\) de Equipa/, 'o cargo por extenso, não o código');
    assert.doesNotMatch(text, /TeamDirector/);
    // O cabeçalho tem duas colunas: o valor sai na linha a seguir ao rótulo,
    // ao lado do ID do consultor (T1).
    assert.match(text, /API Pessoais:\s*\n\s*T1 1 300,00 €/, 'a API ativa gravada, não a soma das linhas');
    // Publicado: a linha pessoal só tem o total, sem a decomposição base/complementar.
    const personalRow = text.slice(text.indexOf('AP-1 '), text.indexOf('AP-Z'));
    assert.match(personalRow, /T: 60,00 €/);
    assert.doesNotMatch(personalRow, /\b[BC]: /);
});

test('recibo: cada linha na sua secção, excluídas e linhas a zero fora, totais por secção', async () => {
    const text = await pdfText(fullReceipt);

    assert.doesNotMatch(text, /AP-X/, 'uma apólice excluída não aparece');
    assert.doesNotMatch(text, /99 999/);
    assert.match(text, /AP-Z/, 'sem valor cobrado mas com comissão: aparece');

    assert.match(text, /Produção Pessoal 100,00 € 1 200,00 € 67,00 €/);
    assert.match(text, /\(=\) Líquido Pessoal 62,00 €/);
    assert.match(text, /Subtotal Pessoal 100,00 € 1 200,00 € 82,00 €/, 'ativas + rappel − canceladas');
    assert.match(text, /Produção de Equipa 200,00 € 2 400,00 € 30,00 €/);
    assert.match(text, /\(=\) Líquido Equipa 26,00 €/);
    assert.match(text, /Carteira de Clientes 50,00 € 600,00 € 10,00 €/, 'a cancelada da carteira não entra no total da carteira');
    assert.match(text, /Plano de Royals — — 55,00 €/, 'financiamentos + royal');
    assert.match(text, /Rappel — — 20,00 €/, 'o rappel de todos os baldes, não só do P');
    assert.match(text, /SUBTOTAL DAS LINHAS ATIVAS 350,00 € 4 200,00 € 182,00 €/);
    assert.match(text, /Total API de carteira: 4 200,00 €/);
});

test('recibo: resumo final — devoluções, arredondamento, retenção, dívida e ajustes', async () => {
    const text = await pdfText(fullReceipt);

    assert.match(text, /Total de comissão bruta: 173,40 €/);
    // Sem o total gravado, a devolução é a das canceladas pessoais e de equipa
    // (a da carteira não conta) e é com ela que as contas fecham.
    assert.match(text, /Comissão a devolver \(já descontada na bruta\): 9,00 €/);
    assert.match(text, /Arredondamentos \(já incluídos na bruta\): \+0,40 €/);
    assert.match(text, /Fundo de retenção \(este mês\): 8,67 €/, '5 % da bruta quando não vem gravado');
    assert.match(text, /Fundo de retenção de cancelados \(limite 500,00 €\): 120,00 €\s*\n/, 'limite não atingido: sem «(limite)» no valor');
    assert.match(text, /Dívida de cancelados \(este mês\): 100,00 €/);
    assert.match(text, /Desconto dívida de cancelados: -30,00 €/);
    assert.match(text, /Dívida de cancelados \(após desconto\): 70,00 €/);
    assert.match(text, /Bónus de campanha \+12,50 €/);
    assert.match(text, /Acerto -3,00 €/);
    assert.match(text, /Total Ajustes \+9,50 €/);
    assert.match(text, /Total Líquido: 170,00 €/);
});

test('recibo da gestora de crédito: só financiamentos e processos atribuídos, na bruta', async () => {
    const text = await pdfText({
        groupData: {
            id: 12, month: 3, year: 2026, published: true,
            user: { name: 'Gestora de Teste', role: 'CreditTeamManager', agent_code: 'G1' },
            // 50 financiamento + 125 processos = 175; bruta 175,01 → 1 cêntimo de arredondamento.
            gross_commission: 175.01, retention_fund: 8.75, net_amount: 166.26,
            team_overrides: [{ member_name: 'LFS.03.004', member_role: 'Processo atribuído', base_amount: 1000, override_rate: 0.125, override_amount: 125 }],
            insurance_totals: {},
        },
        commissions: [],
        fundings: [{ type: 'Exclusivo', number: 'LFS.03.001', deed_amount: 125000, commission_rate: 0.0004, commission: 50 }],
    });

    assert.match(text, /Gestora de Teste/);
    assert.match(text, /FINANCIAMENTOS PESSOAIS/);
    assert.doesNotMatch(text, /PRODUCAO PESSOAL/, 'a gestora não tem secções de seguros');
    assert.doesNotMatch(text, /API Pessoais/);
    assert.match(text, /PROCESSOS ATRIBUÍDOS \(12\.5%\)/, 'a taxa com as casas decimais');
    assert.match(text, /Processos Atribuídos \(GC\) — — 125,00 €/);
    assert.match(text, /SUBTOTAL DAS LINHAS ATIVAS .*175,00 €/);
    assert.match(text, /Arredondamentos \(já incluídos na bruta\): \+0,01 €/, 'um cêntimo ainda é arredondamento');
});

test('recibo: 1 € de diferença já não é arredondamento; API de equipa gravada; limite de retenção atingido', async () => {
    const text = await pdfText({
        groupData: {
            id: 120, month: 12, year: 2025, published: false,
            user: { name: 'Consultor de Teste', role: 'Consultant', agent_code: 'T1', wallet_value: 0 },
            gross_commission: 11, retention_fund: 0.55, net_amount: 10.45, commission_refund_total: 0,
            retention_fund_total: 500, retention_fund_cap: 500, retention_fund_remaining: 0,
            insurance_totals: { P: { active_api: 120 }, T: { active_api: 480 } },
        },
        commissions: [commission({ policy_number: 'AP-1', charged_base_ammount: 10, total_api: '120.00', base_commission: 8, complementary_commission: 2, total_commission: 10 })],
    });

    assert.match(text, /Dezembro, 2025/);
    assert.match(text, /Total de comissão bruta: 11,00 €/);
    assert.doesNotMatch(text, /Arredondamentos/, 'uma diferença de 1 € nunca é chamada arredondamento');
    assert.match(text, /API de Equipa:\s*\n\s*480,00 €/, 'a API de equipa gravada aparece mesmo sem linhas de equipa');
    assert.match(text, /Fundo de retenção de cancelados \(limite 500,00 €\): 500,00 € \(limite\)/);
    // Por publicar: a decomposição base/complementar.
    assert.match(text, /B: 8,00 €/);
    assert.match(text, /C: 2,00 €/);
});
