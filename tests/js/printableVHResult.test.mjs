// LF-285 — a impressão do simulador Vida Habitação sai só com os resultados.
//
// Antes, «Imprimir Simulação» chamava `window.print()` e ia a página inteira
// para o papel (formulário, cabeçalho, rodapé). Agora o bloco de resultados
// vive em PrintableVHResult (forwardRef) e o simulador imprime-o com o
// `useReactToPrint`, como o Vida Pleno já fazia.
//
// Duas coisas se verificam aqui:
//   1. o HTML REAL do componente, com um resultado de exemplo: as pessoas
//      seguras, os dados que contam (capital em dívida, prazo, projeção,
//      spread/Euribor, coberturas, fracionamento), o prémio fracionado, a
//      tabela por ano e o aviso legal estão lá — e o formulário NÃO está;
//   2. a ligação no SimulatorVH.jsx (não há harness DOM neste repositório,
//      portanto lê-se a fonte): `window.print()` desapareceu, o ref do
//      `useReactToPrint` é o do PrintableVHResult.
//
// Correr: `node tests/js/printableVHResult.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { readFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const dir = bundleDir('vhprint-');
const out = join(dir, 'printable.mjs');

await build({
    entryPoints: [join(root, 'resources/js/Components/Simulator/PrintableVHResult.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    banner: { js: "import { createRequire as __cr } from 'node:module'; const require = __cr(import.meta.url);" },
    alias: { '@': join(root, 'resources/js') },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl' },
});

const PrintableVHResult = (await import(pathToFileURL(out).href)).default;

// `plain` colapsa todos os espaços (o separador de milhares pt-PT é um NBSP),
// por isso o valor esperado passa pela mesma normalização.
const plain = (html) => html.replace(/<[^>]+>/g, ' ').replace(/&amp;/g, '&').replace(/\s+/g, ' ');
const money = (n) => plain(new Intl.NumberFormat('pt-PT', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(n));

// Fixture inventado (sem dados reais): cotação mensal a 30 anos, 2 pessoas.
const paymentSplittings = [
    { rv_code: '65', name: 'Anual' },
    { rv_code: '77', name: 'Mensal' },
    { rv_code: '83', name: 'Semestral' },
    { rv_code: '84', name: 'Trimestral' },
];
const formData = {
    nome1: 'Pessoa Segura Um',
    dataNascimento1: '1985-03-10',
    nome2: 'Pessoa Segura Dois',
    dataNascimento2: '1988-07-22',
    capitalEmDivida: '150000',
    prazo: '30',
    projeccao: '10',
    spread: '1.2',
    euribor: '2.217',
    capitalAtualizado: true,
    dataInicio: '2026-10-01',
    risks: ['Morte', 'Invalidez Total e Permanente'],
};
const resultData = {
    premioTotalAnual: 240.0, // 20,00 €/mês — acima do mínimo de 10 € por recibo
    detalheSimulacaoProjectado: [
        { ano: 1, capital: 150000, premioTotal: 240.0 },
        { ano: 2, capital: 146000, premioTotal: 252.0 },
        { ano: 3, capital: 142000, premioTotal: 264.0 },
    ],
    simulation_token: 'tok-de-teste',
};

const render = (over = {}) =>
    renderToStaticMarkup(
        React.createElement(PrintableVHResult, {
            formData,
            resultData,
            paymentSplittings,
            numPessoas: 2,
            paymentCode: '77',
            ...over,
        })
    );

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }

test('as pessoas seguras e os dados que contam estão no resultado', () => {
    const text = plain(render());
    assert.ok(text.includes('RESULTADOS DA SIMULAÇÃO'));
    assert.ok(text.includes('SEGURO DE VIDA HABITAÇÃO'));
    assert.ok(text.includes('Pessoa Segura Um'));
    assert.ok(text.includes('10/03/1985'));
    assert.ok(text.includes('Pessoa Segura Dois'));
    assert.ok(text.includes('22/07/1988'));
    assert.ok(text.includes(`Capital em Dívida ${money(150000)} €`), 'capital em dívida formatado');
    assert.ok(text.includes('Prazo do Contrato 30 anos'));
    assert.ok(text.includes('Projeção 10 anos'));
    assert.ok(text.includes('Spread 1,20 %'));
    assert.ok(text.includes('Euribor 2,217 %'));
    assert.ok(text.includes('Atualização de Capitais Sim'));
    assert.ok(text.includes('Data do Início do Contrato 01/10/2026'));
    assert.ok(text.includes('Fracionamento Mensal'));
    assert.ok(text.includes('Morte') && text.includes('Invalidez Total e Permanente'), 'coberturas');
});

test('o prémio fracionado e a tabela por ano batem com a API', () => {
    const text = plain(render());
    assert.ok(text.includes('Prémio: 20,00 €/mensal'), 'prémio do 1.º ano ÷ 12');
    assert.ok(text.includes('Anos Capital Prémio Total Fracionado'), 'cabeçalho da tabela');
    assert.ok(text.includes(`1 ${money(150000)} € 20,00 €`), 'linha do ano 1');
    assert.ok(text.includes(`2 ${money(146000)} € 21,00 €`), 'linha do ano 2');
    assert.ok(text.includes(`3 ${money(142000)} € 22,00 €`), 'linha do ano 3');
});

test('o aviso legal é o rodapé do documento', () => {
    const text = plain(render());
    assert.ok(text.includes('não constituem uma proposta de seguro vinculativa'));
    assert.ok(text.includes('não dispensa a leitura da documentação pré-contratual'));
    assert.ok(text.includes('Real Vida Seguros'));
});

test('o formulário NÃO faz parte do que se imprime', () => {
    const html = render();
    assert.ok(!html.includes('<input'), 'nenhum campo de formulário');
    assert.ok(!html.includes('<form'), 'nenhum <form>');
    assert.ok(!html.includes('Selecione o número de pessoas seguras'));
    assert.ok(!html.includes('NIF do Tomador'));
    assert.ok(!/>\s*Simular\s*</.test(html), 'o botão Simular fica fora do bloco impresso');
    // Os botões e a tabela estática de descontos ficam no ecrã mas escondem-se
    // na impressão (print:hidden = @media print, também no iframe do react-to-print).
    assert.match(html, /class="[^"]*print:hidden[^"]*"[^>]*>\s*<button[^>]*>Imprimir Simulação/);
    assert.match(html, /<div class="print:hidden">\s*<section/);
});

test('o que o ecrã não mostrava continua a não mostrar: só vai para o papel', () => {
    // Revisão do #334: o bloco no ecrã fica EXATAMENTE como em main (dois
    // cartões à esquerda, sem Projeção, sem aviso legal). Estes três blocos
    // existem no DOM (estão dentro da raiz impressa) mas só com @media print.
    const html = render();
    assert.match(html, /<div class="hidden print:block[^"]*">\s*<p><b>Capital em Dívida<\/b><\/p>/, 'cartão capital/spread/Euribor só na impressão');
    assert.match(html, /<div class="hidden print:block">\s*<br\/>\s*<p><b>Projeção<\/b><\/p>/, 'linha Projeção só na impressão');
    assert.match(html, /<section class="hidden print:block[^"]*">\s*<p>Simulação emitida em/, 'aviso legal só na impressão');
    // O cartão da esquerda que fica no ecrã continua a ser o de sempre (2 cartões).
    const screenCards = (html.match(/<div class="p-4 md:p-8[^"]*bg-white rounded-2xl[^"]*"/g) || []).length;
    assert.equal(screenCards, 3, 'no ecrã: pessoas seguras + coberturas à esquerda, datas/prazo à direita');
});

test('com uma pessoa só, a segunda não aparece; sem fracionamento válido cai no mínimo de 10 €', () => {
    // Âncora (LF-100369): com duas pessoas o rótulo existe — sem isto, o
    // negativo abaixo passava com qualquer texto.
    assert.ok(plain(render({ numPessoas: 2 })).includes('Nome da 2.ª Pessoa'));
    const one = plain(render({ numPessoas: 1 }));
    assert.ok(!one.includes('Pessoa Segura Dois'));
    assert.ok(!one.includes('Nome da 2.ª Pessoa'));
    // 60 €/ano mensal daria 5 € < 10 €: alarga para Trimestral (15 €).
    const small = plain(render({ resultData: { ...resultData, premioTotalAnual: 60 } }));
    assert.ok(small.includes('Prémio: 15,00 €/trimestral'), 'fracionamento ajustado');
    assert.ok(small.includes('Fracionamento Trimestral'));
});

test('sem resultado, a tabela diz que não há dados e o prémio é N/A', () => {
    const text = plain(render({ resultData: { premioTotalAnual: 0, detalheSimulacaoProjectado: [] } }));
    assert.ok(text.includes('Sem dados disponíveis'));
    assert.ok(text.includes('N/A'));
});

test('SimulatorVH.jsx imprime o PrintableVHResult via useReactToPrint, não window.print()', () => {
    // Sem os comentários de linha: o que conta é o código, não a prosa.
    const src = readFileSync(join(root, 'resources/js/Components/Simulator/SimulatorVH.jsx'), 'utf8')
        .replace(/^\s*\/\/.*$/gm, '');
    assert.doesNotMatch(src, /window\.print\(\)/, 'window.print() imprimia a página inteira');
    assert.match(src, /import \{ useReactToPrint \} from "react-to-print"/);
    assert.match(src, /import PrintableVHResult from "\.\/PrintableVHResult"/);
    assert.match(src, /const handlePrint = useReactToPrint\(\{\s*contentRef:\s*printRef,?\s*\}\)/);
    assert.match(src, /<PrintableVHResult\s+ref=\{printRef\}/);
    assert.match(src, /onPrint=\{handlePrint\}/);
    // O ramo público continua a repor o URL de tracking na «Nova Simulação».
    assert.match(src, /onNewSimulation=\{\(\) => \{[\s\S]*?if \(isPublic\) \{[\s\S]*?'\/publico\/simular\/vida-habitacao'/);
});

console.log(`\n${passed} passed`);
