// LF-100427 — os valores de salário saíam em dois formatos errados:
//   • «Os meus recibos» (Pages/Payments/MyReceipts.jsx) usava o
//     `formatarCurrency` (Intl pt-PT, `minimumGroupingDigits: 2`), que NÃO
//     agrupa 4 dígitos: 1234,56 € em vez de 1 234,56 €. Um salário tem quase
//     sempre 4 dígitos, que é exatamente o caso que falha.
//   • a lista da DF (Components/Payments/SalaryPaymentList.jsx) passava ao
//     mesmo `formatarCurrency` uma STRING (`.toFixed(2)`); o
//     `String.prototype.toLocaleString` devolve-a sem mudança: «1250.00», com
//     ponto e sem €.
// Agora os dois usam o `formatEuros` (lib/realEstateProcess.js), o helper que
// agrupa sempre, como o `number_format` do servidor.
//
// Aqui renderiza-se cada componente a sério (harness de react-reconciler) com a
// resposta da API simulada, e lê-se o texto que o utilizador vê. O layout, o
// diálogo Radix, o toast e o uploader ficam substituídos por elementos simples:
// o que está em causa é o texto do valor, não o resto do ecrã.
//
//   node --test tests/js/salaryAmountFormat.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { build } from 'esbuild';
import { mkdirSync, mkdtempSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { act, render } from './reactHarness.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const jsRoot = join(root, 'resources/js');
const NB = '\u00a0'; // o formatEuros separa com espaço inquebrável

// Módulos que só existem no browser (ou que não interessam ao valor).
const STUBS = {
    '@/Layouts/PaymentsLayout': "export default ({ children }) => children;",
    '@/Utils/apiUrl': "export const apiUrl = (p) => p;",
    '@/Components/toast': "export const handleToast = () => {};",
    '@/Components/Comissoes/DateRangeFilter': "export default () => null;",
    './SalaryReceiptUploader': "export default () => null;",
    '@/Components/ui/button': `import { createElement } from 'react';
export const Button = ({ children, onClick }) => createElement('button', { onClick }, children);`,
    '@/Components/ui/dialog': `
export const Dialog = ({ open, children }) => (open ? children : null);
const pass = ({ children }) => children ?? null;
export const DialogContent = pass, DialogHeader = pass, DialogTitle = pass, DialogFooter = pass;`,
};

async function load(rel) {
    const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
    mkdirSync(cache, { recursive: true });
    const dir = mkdtempSync(join(cache, 'salary-'));
    const out = join(dir, 'entry.mjs');
    await build({
        entryPoints: [join(jsRoot, rel)],
        outfile: out,
        bundle: true,
        format: 'esm',
        platform: 'node',
        jsx: 'automatic',
        logLevel: 'silent',
        define: { 'import.meta.env': '{}' },
        external: ['react', 'react/jsx-runtime'],
        banner: { js: "import { createRequire as __cr } from 'node:module'; const require = __cr(import.meta.url);" },
        alias: { '@': jsRoot },
        loader: { '.jsx': 'jsx', '.js': 'jsx' },
        plugins: [{
            name: 'stubs',
            setup(b) {
                const filter = new RegExp(`^(${Object.keys(STUBS).map((k) => k.replace(/[./]/g, '\\$&')).join('|')})$`);
                b.onResolve({ filter }, (a) => ({ path: a.path, namespace: 'stub' }));
                b.onLoad({ filter: /.*/, namespace: 'stub' }, (a) => ({ contents: STUBS[a.path], loader: 'jsx', resolveDir: root }));
            },
        }],
    });
    return (await import(pathToFileURL(out).href)).default;
}

const text = (n) => n.text ?? (n.children ?? []).map(text).join('');
const buttons = (n) => (n.type === 'button' ? [n] : []).concat(...(n.children ?? []).map(buttons));

// O servidor manda `(float) $payment->amount`; o teste também cobre a string
// da coluna decimal (`"1250.0000"`), que é o que chega se o cast desaparecer.
const payment = (id, amount, extra = {}) => ({ id, month: 5, year: 2026, amount, is_paid: false, has_receipt: false, ...extra });

async function mount(Component, props, rows) {
    globalThis.window = globalThis;
    window.axios = { get: async () => ({ data: { data: rows } }) };
    let tree;
    await act(async () => {
        tree = render(React.createElement(Component, props));
    });
    return tree;
}

test('«Os meus recibos» agrupa os milhares de 4 e de 6 dígitos (LF-100427)', async () => {
    const MyReceipts = await load('Pages/Payments/MyReceipts.jsx');
    const tree = await mount(MyReceipts, { auth: { user: { id: 1 } } }, [
        payment(1, 1250),
        payment(2, 1234.56),
        payment(3, 125000),
        payment(4, '1250.0000'),
    ]);
    const shown = text(tree);

    // Âncora: a lista carregou (senão todas as asserções seguintes seriam sobre «A carregar…»).
    assert.match(shown, /Maio 2026/);
    // O caso que falhava: 4 dígitos. O Intl pt-PT dava «1250,00 €».
    assert.ok(shown.includes(`1${NB}250,00${NB}€`), shown);
    assert.ok(shown.includes(`1${NB}234,56${NB}€`), shown);
    // O outro sentido: 6 dígitos também agrupados.
    assert.ok(shown.includes(`125${NB}000,00${NB}€`), shown);
    assert.doesNotMatch(shown, /1250,00|1234,56|1250\.0000/);
});

test('lista de salários da DF: número pt-PT com € na lista e no diálogo «Marcar como Pago» (LF-100427)', async () => {
    const SalaryPaymentList = await load('Components/Payments/SalaryPaymentList.jsx');
    const tree = await mount(SalaryPaymentList, { userId: 1, userName: 'Teste' }, [
        payment(1, 1250, { has_receipt: true }),
        payment(2, 1234.56),
        payment(3, 125000),
        payment(4, '1250.0000'),
    ]);
    const shown = text(tree);

    assert.match(shown, /Maio \/ 2026/);
    assert.ok(shown.includes(`1${NB}250,00${NB}€`), shown);
    assert.ok(shown.includes(`1${NB}234,56${NB}€`), shown);
    assert.ok(shown.includes(`125${NB}000,00${NB}€`), shown);
    // O defeito antigo: a string do toFixed passava intacta.
    assert.doesNotMatch(shown, /1250\.00|1234\.56|125000\.00/);

    // Segundo sítio (antiga linha 514): o diálogo de confirmação do pagamento.
    const markPaid = buttons(tree).find((b) => text(b) === 'Marcar como Pago');
    assert.ok(markPaid, 'o pagamento com recibo tem o botão «Marcar como Pago»');
    await act(async () => markPaid.props.onClick());
    const dialog = text(tree).slice(text(tree).indexOf('Valor:'));
    assert.ok(dialog.startsWith(`Valor:1${NB}250,00${NB}€`), dialog.slice(0, 80));
});
