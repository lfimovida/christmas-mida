// LF-100728 (Plataforma 2.0) — a tabela comum: DataTable, ListRow (a forma de
// lista no telemóvel), SelectBox e TablePager (Components/ui/v2).
//
//   node tests/js/uiV2DataTable.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule } from './renderPage.mjs';
import { render, act } from './reactHarness.mjs';

const inertiaStub = `import React from 'react';
export const Link = ({ href, children, ...p }) => React.createElement('a', { href, ...p }, children);
export const router = { on() { return () => {}; } };
export const usePage = () => ({ props: {} });`;
const ui = await loadModule('Components/ui/v2/index.js', { inertiaStub });
const h = React.createElement;
const html = (el) => renderToStaticMarkup(el);

const rows = [
    { id: 11, name: 'Ana Martins', product: 'Crédito habitação', value: 1382, status: 'Proposta' },
    { id: 12, name: 'Rui Tavares', product: 'Seguro de vida', value: 232000, status: 'Em contacto' },
    { id: 13, name: 'Família Costa', product: 'Multirriscos', value: 90, status: 'Nova' },
];
const columns = [
    { key: 'name', header: 'Cliente', sortable: true, primary: true },
    { key: 'product', header: 'Produto' },
    { key: 'value', header: 'Valor', align: 'end', sortable: true, cell: (r) => `${r.value} €` },
    { key: 'status', header: 'Estado', cell: (r) => h(ui.StatusPill, { tone: 'accent' }, r.status) },
];

// Todos os elementos de um tipo na árvore do reactHarness.
const all = (node, type, out = []) => {
    for (const c of node.children ?? []) {
        if (c.type === type) out.push(c);
        all(c, type, out);
    }
    return out;
};
const text = (node) => (node.text ?? '') + (node.children ?? []).map(text).join('');

// ── DataTable: estrutura ────────────────────────────────────────────────────
test('DataTable: <table> com legenda, cabeçalhos de coluna e o nome como cabeçalho de linha', () => {
    const out = html(h(ui.DataTable, { columns, rows, caption: 'Leads' }));
    assert.match(out, /<table[^>]*>.*<caption class="sr-only">Leads<\/caption>/);
    assert.equal(out.match(/<th scope="col"/g).length, 4);
    assert.equal(out.match(/<th scope="row"/g).length, 3, 'uma célula de cabeçalho por linha, na coluna primary');
    assert.match(out, /<th scope="row"[^>]*>Ana Martins<\/th>/);
    assert.match(out, /<span class="[^"]*bg-surface-accent-subtle[^"]*">Proposta<\/span>/, 'a célula pode ser JSX');
    assert.match(out, /<td class="[^"]*text-right[^"]*tabular-nums[^"]*">1382 €<\/td>/, 'números à direita, largura fixa');
});

test('DataTable: rowHref põe UM link por linha, no nome; sem rowHref não há links', () => {
    const out = html(h(ui.DataTable, { columns, rows, rowHref: (r) => `/leads/${r.id}` }));
    assert.equal(out.match(/<a /g).length, 3);
    assert.match(out, /<th scope="row"[^>]*><a href="\/leads\/12" class="[^"]*focus-visible:ring-2[^"]*">Rui Tavares<\/a>/);
    assert.doesNotMatch(html(h(ui.DataTable, { columns, rows })), /<a /);
});

test('DataTable: ordenação — aria-sort só na coluna ativa, botões só nas colunas ordenáveis', () => {
    const out = html(h(ui.DataTable, { columns, rows, sort: { key: 'value', direction: 'desc' }, onSort() {} }));
    assert.match(out, /<th scope="col" aria-sort="descending"[^>]*><button type="button"[^>]*>Valor<svg/);
    assert.equal(out.match(/aria-sort=/g).length, 1, 'as outras colunas não dizem nada (não "none" em todas)');
    assert.equal(out.match(/<button/g).length, 2, 'Cliente e Valor');
    assert.match(html(h(ui.DataTable, { columns, rows, sort: { key: 'name', direction: 'asc' }, onSort() {} })), /aria-sort="ascending"/);
    assert.doesNotMatch(html(h(ui.DataTable, { columns, rows, sort: { key: 'name', direction: 'asc' } })), /<button/, 'sem onSort, o cabeçalho é só texto');
    assert.equal(ui.sortIconFor(columns[0], { key: 'value', direction: 'asc' }).displayName, 'ArrowUpDown');
    assert.equal(ui.sortIconFor(columns[2], { key: 'value', direction: 'asc' }).displayName, 'ArrowUp');
    assert.equal(ui.sortIconFor(columns[2], { key: 'value', direction: 'desc' }).displayName, 'ArrowDown');
});

test('DataTable: lista vazia mostra o texto de vazio (role=status) e não desenha a tabela', () => {
    const out = html(h(ui.DataTable, { columns, rows: [], empty: 'Sem resultados para «Tavares».' }));
    assert.match(out, /role="status"[^>]*>Sem resultados para «Tavares»\.</);
    assert.doesNotMatch(out, /<table/);
    assert.match(html(h(ui.DataTable, { columns, rows: null })), />Sem resultados\.</);
});

test('DataTable: ações por linha numa última coluna com cabeçalho só para o leitor de ecrã', () => {
    const out = html(h(ui.DataTable, { columns, rows, rowActions: (r) => h('button', { type: 'button', 'aria-label': `Mais ações: ${r.name}` }, '⋮') }));
    assert.match(out, /<th scope="col" class="w-px[^"]*"><span class="sr-only">Ações<\/span><\/th>/);
    assert.equal(out.match(/aria-label="Mais ações: /g).length, 3);
});

// ── DataTable: seleção ──────────────────────────────────────────────────────
test('DataTable: seleção — caixa por linha com nome próprio, linha selecionada em accent-subtle', () => {
    const out = html(h(ui.DataTable, { columns, rows, selection: { selected: [12], onChange() {} } }));
    assert.match(out, /aria-label="Selecionar todas as linhas desta página"/);
    assert.match(out, /aria-label="Selecionar Ana Martins"/);
    assert.match(out, /<tr class="[^"]*bg-surface-accent-subtle[^"]*"><td[^>]*><label[^>]*><input type="checkbox" aria-label="Selecionar Rui Tavares"[^>]*checked=""/);
    const unselected = out.match(/<tr class="([^"]*)"><td[^>]*><label[^>]*><input type="checkbox" aria-label="Selecionar Ana Martins"/)[1];
    assert.match(unselected, /hover:bg-surface-muted/);
    assert.doesNotMatch(unselected, /accent-subtle/);
    assert.doesNotMatch(html(h(ui.DataTable, { columns, rows, selection: { selected: [12] } })), /checkbox/, 'sem onChange não há seleção');
});

test('toggleAllKeys/toggleKey: o cabeçalho só mexe nas linhas visíveis e não perde as outras', () => {
    assert.deepEqual(ui.toggleAllKeys([], [1, 2]), [1, 2]);
    assert.deepEqual(ui.toggleAllKeys([9, 1], [1, 2]), [9, 1, 2], 'algumas → todas, a 9 (outra página) fica');
    assert.deepEqual(ui.toggleAllKeys([9, 1, 2], [1, 2]), [9], 'todas → nenhuma desta página');
    assert.deepEqual(ui.toggleAllKeys(undefined, []), []);
    assert.deepEqual(ui.toggleKey([1], 2, true), [1, 2]);
    assert.deepEqual(ui.toggleKey([1, 2], 2, true), [1, 2]);
    assert.deepEqual(ui.toggleKey([1, 2], 1, false), [2]);
});

test('DataTable montada: clicar nas caixas devolve as chaves certas; o cabeçalho fica misto com algumas', () => {
    const calls = [];
    let setSel;
    function Host() {
        const [selected, set] = React.useState([]);
        setSel = set;
        return h(ui.DataTable, { columns, rows, selection: { selected, onChange: (k) => { calls.push(k); set(k); } } });
    }
    const root = render(h(Host));
    const boxes = () => all(root, 'input');
    assert.equal(boxes().length, 4);
    act(() => boxes()[2].props.onChange({ target: { checked: true } }));
    assert.deepEqual(calls.at(-1), [12]);
    assert.equal(boxes()[0].props.checked, false);
    // o estado misto é a propriedade DOM `indeterminate`, escrita no efeito
    // (no harness o nó é um objeto simples e a escrita fica lá)
    assert.equal(boxes()[0].indeterminate, true, 'uma de três → cabeçalho misto');
    act(() => boxes()[0].props.onChange({ target: { checked: true } }));
    assert.deepEqual(calls.at(-1), [12, 11, 13], 'algumas → todas');
    assert.equal(boxes()[0].props.checked, true);
    act(() => boxes()[0].props.onChange({ target: { checked: false } }));
    assert.deepEqual(calls.at(-1), [], 'todas → nenhuma');
    act(() => setSel([11, 12, 13]));
    act(() => boxes()[1].props.onChange({ target: { checked: false } }));
    assert.deepEqual(calls.at(-1), [12, 13]);
    root.unmount();
});

test('SelectBox: escreve `indeterminate` no elemento só quando misto e não marcado', () => {
    const forwarded = [];
    function Host({ checked, indeterminate }) {
        return h(ui.SelectBox, { checked, indeterminate, label: 'x', ref: (n) => n && forwarded.push(n) });
    }
    const root = render(h(Host, { checked: false, indeterminate: true }));
    const input = all(root, 'input')[0];
    assert.equal(input.indeterminate, true);
    assert.equal(forwarded[0], input, 'o ref de quem chama recebe o <input>');
    root.unmount();
    const root2 = render(h(Host, { checked: true, indeterminate: true }));
    assert.equal(all(root2, 'input')[0].indeterminate, false, 'marcada ganha ao misto');
    assert.equal(all(root2, 'svg').length >= 1, true);
    root2.unmount();
    const out = html(h(ui.SelectBox, { checked: false, indeterminate: true, label: 'Selecionar todas' }));
    assert.match(out, /<input type="checkbox" aria-label="Selecionar todas"/);
    assert.match(out, /<label[^>]*before:-inset-3/, "área de toque de 44 px");
    assert.equal(out.match(/<svg/g).length, 2, 'visto (escondido até marcar) + traço do misto');
});

// ── Telemóvel: ListRow ──────────────────────────────────────────────────────
test('DataTable com mobileRow: tabela a partir de md, lista de ListRow abaixo de md', () => {
    const out = html(h(ui.DataTable, {
        columns, rows, caption: 'Leads', rowHref: (r) => `/leads/${r.id}`,
        mobileRow: (r) => ({ title: r.name, subtitle: r.product, aside: h(ui.StatusPill, { tone: 'accent' }, r.status), meta: 'há 2 dias' }),
    }));
    assert.match(out, /<div class="overflow-x-auto hidden md:block"><table/);
    assert.match(out, /<ul class="[^"]*md:hidden[^"]*" aria-label="Leads">/);
    const list = out.slice(out.indexOf('<ul'));
    assert.equal(list.match(/<li /g).length, 3);
    assert.match(list, /<a href="\/leads\/11" class="[^"]*after:absolute[^"]*after:inset-0[^"]*">Ana Martins<\/a>/, 'a linha inteira abre o registo, com um só link');
    assert.match(list, />Crédito habitação</);
    assert.match(list, /<span class="text-xs leading-4 text-fg-secondary">há 2 dias<\/span>/);
    assert.doesNotMatch(html(h(ui.DataTable, { columns, rows })), /<ul|md:hidden/, 'sem mobileRow a tabela desliza, não há lista');
    assert.match(html(h(ui.DataTable, { columns, rows })), /<div class="overflow-x-auto"><table/);
});

test('ListRow: seleção no telemóvel — caixa por cima do link (z-10), linha selecionada em accent-subtle', () => {
    const out = html(h(ui.DataTable, {
        columns, rows, rowHref: (r) => `/leads/${r.id}`,
        selection: { selected: [13], onChange() {}, rowLabel: (r) => `Escolher ${r.name}` },
        mobileRow: (r) => ({ title: r.name }),
    }));
    const list = out.slice(out.indexOf('<ul'));
    assert.match(list, /<li class="[^"]*bg-surface-accent-subtle[^"]*"><label class="[^"]*relative z-10[^"]*"><input type="checkbox" aria-label="Escolher Família Costa"[^>]*checked=""/);
    assert.equal(list.match(/type="checkbox"/g).length, 3);
    assert.doesNotMatch(list, /aria-selected/, 'aria-selected não é válido num <li> de lista');
});

test('ListRow sozinho: sem href não há link; leading e aside opcionais; título JSX sem [object Object]', () => {
    const plain = html(h(ui.ListRow, { title: 'Ana Martins', subtitle: 'Crédito habitação' }));
    assert.match(plain, /^<li/);
    assert.doesNotMatch(plain, /<a |checkbox|items-end/);
    const full = html(h(ui.ListRow, { as: 'div', title: h('b', null, 'Ana'), leading: h('span', null, 'AM'), aside: 'Proposta', onSelectedChange() {} }));
    assert.match(full, /^<div/);
    assert.match(full, /aria-label="Selecionar linha"/);
    assert.doesNotMatch(full, /object Object/);
    assert.match(full, />AM</);
});

// ── TablePager ──────────────────────────────────────────────────────────────
test('rangeLabel: «de–até de total», agrupando 4 e 6 dígitos como o PHP; página fora do fim corrigida', () => {
    assert.equal(ui.rangeLabel(1, 25, 1382), '1–25 de 1.382');
    assert.equal(ui.rangeLabel(56, 25, 1382), '1.376–1.382 de 1.382');
    assert.equal(ui.rangeLabel(999, 25, 1382), '1.376–1.382 de 1.382');
    assert.equal(ui.rangeLabel(2, 100, 232000), '101–200 de 232.000');
    assert.equal(ui.rangeLabel('lixo', 9, 9), '1–9 de 9');
    assert.equal(ui.rangeLabel(1, 25, 0), '0 de 0');
});

test('TablePager: <nav> com nome, anterior desativado na 1.ª página, nada com uma só página', () => {
    const out = html(h(ui.TablePager, { page: 1, pageSize: 25, total: 60, onPageChange() {} }));
    assert.match(out, /^<nav aria-label="Paginação da tabela"/);
    assert.match(out, /aria-live="polite">1–25 de 60</);
    assert.match(out, /<button type="button" class="[^"]*" disabled="" aria-label="Página anterior">/);
    assert.doesNotMatch(out, /disabled="" aria-label="Página seguinte"/);
    assert.equal(html(h(ui.TablePager, { page: 1, pageSize: 25, total: 25, onPageChange() {} })), '');
    const end = html(h(ui.TablePager, { page: 9, pageSize: 25, total: 60, onPageChange() {} }));
    assert.match(end, />51–60 de 60</);
    assert.match(end, /disabled="" aria-label="Página seguinte"/);
});

test('TablePager montado: seguinte/anterior chamam onPageChange com a página vizinha, nunca fora do intervalo', () => {
    const got = [];
    const root = render(h(ui.TablePager, { page: 2, pageSize: 10, total: 30, onPageChange: (n) => got.push(n) }));
    const [prev, next] = all(root, 'button');
    act(() => prev.props.onClick());
    act(() => next.props.onClick());
    assert.deepEqual(got, [1, 3]);
    root.unmount();
    const root3 = render(h(ui.TablePager, { page: 3, pageSize: 10, total: 30, onPageChange: (n) => got.push(n) }));
    act(() => all(root3, 'button')[1].props.onClick());
    assert.deepEqual(got, [1, 3], 'na última página o seguinte não chama');
    assert.match(text(root3), /21–30 de 30/);
    root3.unmount();
});

// ── Revisão adversarial (LOW 1–5) ───────────────────────────────────────────
test('revisão: mobileRow com href: undefined não apaga o link de rowHref no telemóvel', () => {
    const out = html(h(ui.DataTable, { columns, rows, rowHref: (r) => `/leads/${r.id}`, mobileRow: (r) => ({ title: r.name, href: undefined }) }));
    const list = out.slice(out.indexOf('<ul'));
    assert.equal(list.match(/<a href="\/leads\//g).length, 3);
});

test('revisão: ListRow selecionada não leva o hover (o hover ganhava ao destaque)', () => {
    const cls = html(h(ui.ListRow, { title: 'Ana', href: '/x', selected: true, onSelectedChange() {} })).match(/^<li class="([^"]*)"/)[1];
    assert.match(cls, /bg-surface-accent-subtle/);
    assert.doesNotMatch(cls, /hover:bg-surface-muted/);
    assert.match(html(h(ui.ListRow, { title: 'Ana', href: '/x' })), /^<li class="[^"]*hover:bg-surface-muted/);
});

test('revisão: a área de toque de 44 px está no <label>, não no <input> (Firefox)', () => {
    const out = html(h(ui.SelectBox, { label: 'x' }));
    assert.match(out, /^<label class="[^"]*before:-inset-3[^"]*"><input/);
    assert.doesNotMatch(out.match(/<input[^>]*>/)[0], /before:/);
});

test('revisão: TablePager sem pageSize conta páginas e rótulo com o mesmo tamanho', () => {
    assert.equal(ui.rangeLabel(1, undefined, 60), '1–24 de 60');
    assert.equal(ui.rangeLabel(3, 0, 60), '49–60 de 60');
    assert.match(html(h(ui.TablePager, { page: 1, total: 60, onPageChange() {} })), />1–24 de 60</);
});

// ── revisão t43 (#999 a1): contraste da caixa por marcar (WCAG 1.4.11, ≥ 3:1) ──
test('SelectBox: a borda da caixa por marcar tem ≥ 3:1 sobre branco, linha selecionada e surface-muted', async () => {
    const { join, dirname, resolve } = await import('node:path');
    const { fileURLToPath, pathToFileURL } = await import('node:url');
    const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
    const { semantic } = await import(pathToFileURL(join(root, 'design-tokens.js')).href);
    const out = html(h(ui.SelectBox, { checked: false, onCheckedChange() {}, label: 'X' }));
    const border = out.match(/<input[^>]*class="[^"]*\bborder-((?:icon|line|fg)-[a-z]+)\b/)?.[1];
    assert.ok(border, 'a caixa tem uma cor de borda 2.0');
    const [group, ...rest] = border.split('-');
    const hex = semantic[group][rest.join('-') || 'DEFAULT'];
    const lum = (c) => { const [r, g, b] = c.match(/\w\w/g).map((x) => parseInt(x, 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
    const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05); };
    for (const bg of ['raised', 'accent-subtle', 'muted']) {
        const r = ratio(hex, semantic.surface[bg]);
        assert.ok(r >= 3, `border-${border} sobre surface-${bg}: ${r.toFixed(2)}:1`);
    }
});

