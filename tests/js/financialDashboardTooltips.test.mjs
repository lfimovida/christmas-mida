// LF-1376 — todos os cartões do painel da Diretora Financeira explicam-se.
//
// Renderiza a árvore REAL (Components/Dashboard/FinancialDirectorDashboard.jsx)
// nas duas configurações da flag `experimental` (LF-100260) e verifica que:
//
//  - com a flag DESLIGADA a barra tem os separadores de hoje mais Cobranças, e
//    NÃO tem o «Fecho do mês»;
//  - com a flag LIGADA a barra é Fecho do mês · Cobranças · Carteiras ·
//    Produção, e Contratos/Total/Despesas/Pagamentos desapareceram;
//  - todo o elemento marcado `data-dashboard-card="<nome>"` tem um InfoTip que
//    o nomeia, com texto que é uma frase a sério e que diz o período.
//
// Como no teste do consultor (LF-1390), o InfoTip — um Popover da Radix, cujo
// texto só existe no DOM enquanto está aberto — é trocado por um stub que
// imprime label + texto inline. Os cartões são encontrados pelo marcador e não
// por uma lista escrita à mão: um cartão novo sem tooltip falha no momento em
// que ganha o marcador. As listas abaixo são o chão — falham se um cartão
// conhecido perder o marcador.
//
// Correr: `node tests/js/financialDashboardTooltips.test.mjs`.
import assert from 'node:assert';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// `features` é a prop partilhada por HandleInertiaRequests que o useFeatures lê.
const INERTIA_STUB = `
import React from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {}, page: { url: '/painel' } };
export const usePage = () => ({ props: { features: globalThis.__features ?? {}, auth: { user: globalThis.__user ?? { can_access_insurance: true } } } });
export const Link = ({ href, children, ...rest }) => React.createElement('a', { href }, children);
export const Head = () => null;
export const useForm = (data) => ({ data, setData() {}, post() {}, get() {}, processing: false, errors: {} });
`;

const INFOTIP_STUB = `
import React from 'react';
export default function InfoTip({ label = 'Mais informação', children }) {
    return React.createElement('span', { 'data-infotip': label }, children);
}
`;

globalThis.route = (name) => '/__route__/' + name;
globalThis.window = { location: { search: '', pathname: '/painel', origin: 'http://localhost' }, history: { state: {}, replaceState() {} } };

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'financial-tooltips-'));
const inertiaStub = join(dir, 'inertia-stub.js');
const infoTipStub = join(dir, 'infotip-stub.js');
writeFileSync(inertiaStub, INERTIA_STUB);
writeFileSync(infoTipStub, INFOTIP_STUB);
const out = join(dir, 'financial.mjs');

await build({
    entryPoints: [join(root, 'resources/js/Components/Dashboard/FinancialDirectorDashboard.jsx')],
    outfile: out,
    bundle: true,
    format: 'esm',
    platform: 'node',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: {
        '@': join(root, 'resources/js'),
        '@inertiajs/react': inertiaStub,
    },
    plugins: [{
        name: 'infotip-stub',
        setup(b) {
            b.onResolve({ filter: /(^|\/)InfoTip(\.jsx)?$/ }, () => ({ path: infoTipStub }));
        },
    }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});

const { default: FinancialDirectorDashboard } = await import(pathToFileURL(out).href);

const decode = (s) => s
    .replace(/&quot;/g, '"').replace(/&#x27;/g, "'").replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>');

const render = (reference, resultados, { experimental = false, user = { can_access_insurance: true } } = {}) => {
    globalThis.__features = { experimental };
    globalThis.__user = user;
    return renderToStaticMarkup(
        React.createElement(FinancialDirectorDashboard, { role: 'FinancialDirector', reference, resultados }),
    );
};

const inventory = (html) => {
    const cards = [...html.matchAll(/data-dashboard-card="([^"]*)"/g)].map((m) => decode(m[1]));
    const tips = [...html.matchAll(/<span data-infotip="([^"]*)">([\s\S]*?)<\/span>/g)]
        .map((m) => [decode(m[1]), decode(m[2].replace(/<[^>]+>/g, ' ')).replace(/\s+/g, ' ').trim()]);
    return { cards, tips };
};

const assertCovered = (tab, html, floor) => {
    const { cards, tips } = inventory(html);

    for (const name of floor) {
        assert.ok(cards.includes(name), `${tab}: cartão "${name}" perdeu o marcador data-dashboard-card`);
    }

    for (const name of new Set(cards)) {
        const match = tips.find(([label]) => label.includes(name));
        assert.ok(match, `${tab}: cartão "${name}" não tem tooltip que o nomeie (labels: ${tips.map(([l]) => l).join(' | ')})`);
        const [, text] = match;
        assert.ok(text.length >= 40, `${tab}: tooltip de "${name}" é curto demais para explicar seja o que for: "${text}"`);
        assert.ok(
            /per[íi]odo|m[êe]s|ano|sem limite|desde sempre|agora/i.test(text),
            `${tab}: tooltip de "${name}" não diz em que período lê: "${text}"`,
        );
    }

    return cards.length;
};

// --- A barra de separadores ------------------------------------------------

const off = render('payments', { payments: {} }, { experimental: false });
for (const label of ['Contratos', 'Total', 'Despesas', 'Pagamentos', 'Cobranças', 'Carteiras', 'Produção']) {
    assert.ok(off.includes(`>${label}</div>`), `flag desligada: falta o separador "${label}"`);
}
assert.ok(!off.includes('>Fecho do mês</div>'), 'flag desligada: «Fecho do mês» não pode aparecer');

const on = render('close', { close: {} }, { experimental: true });
for (const label of ['Fecho do mês', 'Cobranças', 'Carteiras', 'Produção']) {
    assert.ok(on.includes(`>${label}</div>`), `flag ligada: falta o separador "${label}"`);
}
for (const label of ['Contratos', 'Total', 'Despesas', 'Pagamentos']) {
    assert.ok(!on.includes(`>${label}</div>`), `flag ligada: "${label}" tinha de sair da barra`);
}

// charges() devolve 404 a uma conta só de crédito, por isso o botão não pode
// lá estar — um atalho que aterra num erro lê-se como página avariada.
const creditOnly = render('wallets', { global: {}, by_user: {}, chart: {} }, { user: { can_access_insurance: false } });
assert.ok(!creditOnly.includes('>Cobranças</div>'), 'conta só de crédito não pode ver o botão Cobranças');
assert.ok(creditOnly.includes('>Carteiras</div>'), 'os restantes separadores continuam lá');

// O painel do CEO tem de saber desenhar o mesmo separador: a rota aceita-o, e
// um papel autorizado sem ramo apanha um ecrã em branco.
const ceoOut = await build({
    entryPoints: [join(root, 'resources/js/Components/Dashboard/CEODashboard.jsx')],
    outfile: join(dir, 'ceo.mjs'),
    bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    define: { 'import.meta.env': '{}' },
    external: ['react', 'react-dom', 'react/jsx-runtime'],
    alias: { '@': join(root, 'resources/js'), '@inertiajs/react': inertiaStub },
    plugins: [{ name: 'infotip-stub', setup(b) { b.onResolve({ filter: /(^|\/)InfoTip(\.jsx)?$/ }, () => ({ path: infoTipStub })); } }],
    banner: { js: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);" },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.css': 'empty', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl', '.webp': 'dataurl' },
});
void ceoOut;
const { default: CEODashboard } = await import(pathToFileURL(join(dir, 'ceo.mjs')).href);
const renderCeo = (reference, resultados, experimental) => {
    globalThis.__features = { experimental };
    globalThis.__user = { can_access_insurance: true };
    return renderToStaticMarkup(React.createElement(CEODashboard, { role: 'CEO', reference, resultados }));
};

const ceoOff = renderCeo('payments', { payments: {} }, false);
assert.ok(!ceoOff.includes('>Fecho do mês</div>'), 'CEO com a flag desligada não pode ver o Fecho do mês');
for (const label of ['Contratos', 'Total', 'Despesas', 'Pagamentos', 'Cobranças']) {
    assert.ok(ceoOff.includes(`>${label}</div>`), `CEO: o separador "${label}" não pode desaparecer`);
}
const ceoOn = renderCeo('close', { close: {} }, true);
assert.ok(ceoOn.includes('>Fecho do mês</div>'), 'CEO com a flag ligada tem de ver o Fecho do mês');
for (const label of ['Contratos', 'Total', 'Despesas', 'Pagamentos']) {
    assert.ok(ceoOn.includes(`>${label}</div>`), `CEO: "${label}" continua lá com a flag ligada — a proposta é sobre o painel dela`);
}
assert.ok(ceoOn.includes('data-dashboard-card="Escriturados por marcar"'), 'CEO: o Fecho do mês tem de renderizar, não ficar em branco');

// --- Fecho do mês (a proposta) ---------------------------------------------

const close = {
    close: {
        year: 2026,
        month: 7,
        queue: { awaiting_registration: 6, route: '/financeira/escriturados', generate_route: '/comissoes/gerar' },
        commissions: {
            generated: 14, without_receipt: 14, unpaid: 14, paid: 0,
            net_amount: 3311.21, unpaid_amount: 3311.21, route: '/comissoes/financeira',
        },
        deeds: { count: 3, amount: 534110.56 },
        salaries: { count: 0, amount: 0, route: '/pagamentos/interno' },
        debt: { people: 7, amount: 847.56 },
    },
};

const fecho = assertCovered('Fecho do mês', render('close', close, { experimental: true }), [
    'Escriturados por marcar',
    'Comissões geradas', 'Total líquido', 'Sem recibo', 'Por pagar', 'Valor por pagar', 'Pagas',
    'Escrituras do mês', 'Valor escriturado',
    'Salários internos', 'Salários lançados', 'Dívida de cancelados', 'Pessoas com dívida',
]);
assert.strictEqual(fecho, 13, `Fecho do mês: 1 fila + 6 comissões + 2 escrituras + 4 internos/dívida, encontrados ${fecho}`);

// Os títulos de secção têm o seu próprio ⓘ.
const { tips: fechoTips } = inventory(render('close', close, { experimental: true }));
for (const section of ['Antes de gerar', 'Fecho de julho de 2026', 'Escrituras registadas em julho de 2026', 'Internos e dívida']) {
    assert.ok(
        fechoTips.some(([label]) => label === `Como funciona "${section}"`),
        `Fecho do mês: a secção "${section}" não tem ⓘ`,
    );
}

// Com a fila vazia o aviso de «marcar antes de gerar» não aparece.
const semFila = render('close', { close: { ...close.close, queue: { ...close.close.queue, awaiting_registration: 0 } } }, { experimental: true });
assert.ok(!semFila.includes('Há escrituras por registar'), 'fila vazia não pode avisar');
assert.ok(render('close', close, { experimental: true }).includes('Há escrituras por registar'), 'fila com trabalho tem de avisar');

// --- Pagamentos (fica com a flag desligada) --------------------------------

const payments = {
    payments: {
        totalGastos: 0, ultimoMes: 1883.41, objetivoMensal: 2071.75,
        variacaoGastos: -100, variacaoUltimoMes: 12.5, variacaoObjetivo: -100,
        grupoInterno: { aprovadas: 0, emFalta: 0, pendentes: 0 },
        comissoes: { aprovadas: 0, emFalta: 0, pendentes: 0 },
        carteiras: { aprovadas: 0, emFalta: 0, pendentes: 0 },
        lucros: { labels: ['Receitas', 'Despesas', 'Lucro Líquido'], values: [0, 0, 0], valueMax: 0, colors: {} },
        vouchersEntregues: [],
    },
};

const pagamentos = assertCovered('Pagamentos', render('payments', payments), [
    'Total de Gastos', 'Último mês', 'Objetivo Mensal',
    'Aprovadas', 'Em falta', 'Pendentes',
]);
assert.ok(pagamentos >= 12, `Pagamentos: 3 cartões grandes + 9 contadores, encontrados ${pagamentos}`);

const { tips: paymentTips } = inventory(render('payments', payments));
for (const section of ['Pagamentos Grupo Interno', 'Pagamentos de Comissões', 'Pagamentos de Carteiras', 'Vouchers Entregues', 'Lucros e Prejuízos']) {
    assert.ok(
        paymentTips.some(([label]) => label === `Como funciona "${section}"`),
        `Pagamentos: a secção "${section}" não tem ⓘ`,
    );
}
// O ⓘ do «Objetivo Mensal» tem mesmo de dizer que não é uma meta da L&F.
const objetivo = paymentTips.find(([label]) => label.includes('Objetivo Mensal'));
assert.ok(/não é uma meta definida pela L&F/i.test(objetivo[1]), 'o ⓘ do Objetivo Mensal tem de desmentir a palavra «objetivo»');

// --- Despesas / Total / Contratos ------------------------------------------

const zeros = Array(12).fill(0);

const despesas = assertCovered('Despesas', render('expenses', {
    dash: { cancelados: zeros, recuperados: zeros, entradas: zeros, despesas: zeros, labels: [] },
    financial: { totalGastos: 0, totalEntradas: 0, variacaoGastos: 0, variacaoEntradas: 0 },
    expenses: { items: [], maisCaras: [] },
}), ['Total de Gastos deste Mês', 'Total de Entradas deste Mês', 'Despesas Mais Caras deste Mês']);
assert.strictEqual(despesas, 3, `Despesas: 3 cartões, encontrados ${despesas}`);

const total = assertCovered('Total', render('total', {
    dash: { gastosInternos: zeros, recuperados: zeros, labels: [] },
    financial: { entradasMes: 0, gastosMes: 0, variacaoEntradas: 0, variacaoGastos: 0 },
}), ['Entradas Neste Mês', 'Gastos Neste Mês']);
assert.strictEqual(total, 6, `Total: os mesmos 2 cartões repetidos nos 3 blocos, encontrados ${total}`);

const contratos = assertCovered('Contratos', render('contracts', {
    dash: { gastosInternos: zeros, recuperados: zeros, labels: [] },
    contracts: { assinados: 0, variacao: 0, ranking: [] },
}), ['Contratos Assinados Neste Mês']);
assert.strictEqual(contratos, 1, `Contratos: 1 cartão, encontrados ${contratos}`);

// --- Carteiras (fica nas duas configurações) -------------------------------

const wallets = {
    global: { wallet_value: 616572.2, portfolio_value: 616572.2, paid_value: 318868.41, total_expected_payments: 6551.54 },
    by_user: { wallet_values: [], expected_payments: [], cancelled_wallet: {} },
    chart: { data: zeros, labels: [] },
    selected_user_id: null,
    selected_user: null,
    is_anonymized: false,
};

const carteiras = assertCovered('Carteiras', render('wallets', wallets), ['Total Pagamentos Esperados']);
assert.ok(carteiras >= 1, `Carteiras: pelo menos o cartão de pagamentos esperados, encontrados ${carteiras}`);

// A ficha de uma pessoa (o que se abre ao clicar num cartão da lista).
const walletUser = {
    ...wallets,
    selected_user_id: 9,
    selected_user: { id: 9, name: 'Pessoa', email: null, avatar: null },
    by_user: {
        wallet_values: [{
            id: 9, name: 'Pessoa', email: null, wallet_value: 1000, policy_count: 3, avatar: null,
            wallet_unlocked: false, wallet_supported: true, register_date: '2026-01-01',
            unlock_start_date: '2026-01-01', current_api: 1000, required_api: 20000, api_percentage: 5,
            total_expected: 250, current_month_expected: 0,
        }],
        expected_payments: [],
        cancelled_wallet: {},
    },
};
const carteiraPessoa = assertCovered('Carteiras · pessoa', render('wallets', walletUser), [
    'Valor em Carteira', 'Estado do Desbloqueio da Carteira', 'Pagamentos Esperados (Total)',
]);
assert.strictEqual(carteiraPessoa, 3, `Carteiras · pessoa: 3 cartões, encontrados ${carteiraPessoa}`);

const { tips: walletTips } = inventory(render('wallets', wallets));
for (const section of ['Pagamentos de Carteira por Mês (' + new Date().getFullYear() + ')', 'Carteiras por Utilizador']) {
    assert.ok(
        walletTips.some(([label]) => label === `Como funciona "${section}"`),
        `Carteiras: a secção "${section}" não tem ⓘ`,
    );
}

console.log(
    `financialDashboardTooltips: ok (${fecho} Fecho, ${pagamentos} Pagamentos, ${despesas} Despesas, ` +
    `${total} Total, ${contratos} Contratos, ${carteiras}+${carteiraPessoa} Carteiras; barra verificada nas duas configurações da flag)`,
);
