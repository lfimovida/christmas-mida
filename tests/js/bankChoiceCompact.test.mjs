// LF-1143 — (1) a página pública de escolha do banco mostra UM banco de cada
// vez num telemóvel, com os valores, a FINE e o «Escolher» DESSE banco; (2) o
// mapa interno tem a 1.ª coluna e a linha dos bancos fixas dentro do seu scroll,
// em TODAS as linhas (Spread, TAN e estrutura incluídas).
//
// Correr: `node tests/js/bankChoiceCompact.test.mjs`.
import assert from 'node:assert';
import { loadPageModule, renderPage, plain } from './renderPage.mjs';

const mod = await loadPageModule('Public/BankChoice.jsx');
const BankChoice = mod.default;
// Depois do import do renderPage (que define um route() inerte): este devolve o id.
globalThis.route = (name, params) => `/f/${name}/${params?.fineId ?? ''}`;

const bank = (name, prestacao) => ({ bank_name: name, prestacao, duracao: '30', seguro_vida: '40,00€', multirriscos: '20,00€' });
const scenario = (extra = {}) => ({
    index: 0, name: null, type: 'fixa', loan_amount: '150000,00€',
    banks: [bank('ATUAL', '999,99€'), bank('CGD', '111,11€'), bank('BPI', '422,22€'), bank('SANTANDER', '533,33€')],
    finesByBank: { CGD: 41, BPI: 42, SANTANDER: 43 },
    ...extra,
});
const props = (extra = {}) => ({ token: 'tok', processNumber: 'LFS.01.001', scenarios: [scenario()], defaultScenarioIndex: 0, defaultView: 'mensal', ...extra });

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }

// Percorre uma árvore de elementos React (componentes sem hooks chamados à mão).
function find(node, pred, acc = []) {
    if (!node || typeof node !== 'object') return acc;
    if (Array.isArray(node)) { node.forEach((n) => find(n, pred, acc)); return acc; }
    if (node.props && pred(node)) acc.push(node);
    if (node.props) find(node.props.children, pred, acc);
    return acc;
}

test('compact abre no 1.º banco ESCOLHÍVEL (não em ATUAL) e mostra os valores e a FINE desse banco', () => {
    const html = renderPage(BankChoice, props({ compact: true }));
    assert.ok(!/<table/.test(html));
    const card = html.slice(html.indexOf('role="tabpanel"'));
    assert.match(card, /111,11€/);
    assert.ok(!/999,99€/.test(card), 'valores da 1.ª coluna no cartão');
    assert.match(card, /href="\/f\/public\.bank-choice\.fine\/41"/);
    assert.ok(!/fine\/42|fine\/43/.test(card), 'FINE de outro banco');
    assert.match(card, /Escolher/);
});

test('compact: com banco escolhido abre nele, com o separador a verde; sem «Escolher»', () => {
    const html = renderPage(BankChoice, props({ compact: true, selectedBankName: 'BPI' }));
    const card = html.slice(html.indexOf('role="tabpanel"'));
    assert.match(card, /422,22€/);
    assert.match(card, /fine\/42/);
    assert.ok(!/Escolher/.test(card), 'página bloqueada não escolhe');
    assert.match(html, /id="bc-tab-2"[^>]*class="[^"]*bg-green-600/);
});

test('compact: ATUAL (sem FINE) não tem «Escolher» nem «Ver FINE»', () => {
    const html = renderPage(BankChoice, props({ compact: true, scenarios: [scenario({ banks: [bank('ATUAL', '1,00€')], finesByBank: {} })] }));
    const card = html.slice(html.indexOf('role="tabpanel"'));
    assert.ok(!/Escolher|Ver FINE/.test(card));
});

test('separadores: tablist/tab/tabpanel ligados por id', () => {
    const html = renderPage(BankChoice, props({ compact: true }));
    assert.equal((html.match(/role="tab"/g) || []).length, 4);
    assert.match(html, /role="tablist"/);
    assert.match(html, /aria-controls="bc-panel"/);
    assert.match(html, /id="bc-panel"/);
    assert.match(html, /aria-labelledby="bc-tab-1"/);
    assert.equal((html.match(/tabindex="0"/g) || []).length, 1);
});

test('sem compact (SSR / ecrã largo): a grelha de sempre', () => {
    const html = renderPage(BankChoice, props());
    assert.match(html, /<table/);
    assert.ok(!/bank-choice-compact/.test(html));
});

test('«Escolher» chama onPick com O MESMO banco que o quadrado da tabela escolhe', () => {
    const rows = [{ label: 'Prestação', values: ['1', '2'], kind: 'e' }];
    const base = { bank: 'BPI', index: 1, rows, fineHref: '/x', isPseudo: false, locked: false, canPick: true, picked: null, highlighted: null, selectedBankName: null, onPick() {}, panelId: 'p', tabId: 't' };
    const picks = [];
    const tree = mod.CompactBankCard({ ...base, onPick: (b) => picks.push(b) });
    const [btn] = find(tree, (n) => n.type === 'button' && /Selecionar/.test(n.props['aria-label'] || ''));
    assert.ok(btn, 'botão Escolher');
    btn.props.onClick();
    assert.deepEqual(picks, ['BPI']);
    // Os valores vêm da coluna 1.
    assert.match(plain(renderPage(mod.CompactBankCard, base)), /Prestação 2/);
    // Bloqueado ou não escolhível: o botão não existe.
    for (const extra of [{ locked: true }, { canPick: false }]) {
        const t = mod.CompactBankCard({ ...base, ...extra });
        assert.equal(find(t, (n) => n.type === 'button').length, 0);
    }
});

test('hook: valor inicial vem do matchMedia; muda com o evento; desliga ao sair', () => {
    const listeners = new Set();
    const mq = { matches: true, addEventListener: (_e, f) => listeners.add(f), removeEventListener: (_e, f) => listeners.delete(f) };
    const win = { matchMedia: (q) => { assert.equal(q, '(max-width: 639px)'); return mq; } };
    assert.equal(mod.initialCompact(win), true);
    mq.matches = false;
    assert.equal(mod.initialCompact(win), false);
    assert.equal(mod.initialCompact(undefined), false);
    assert.equal(mod.initialCompact({}), false);
    const seen = [];
    mq.matches = true;
    const off = mod.subscribeCompact(win, (v) => seen.push(v));
    assert.deepEqual(seen, [true]);
    mq.matches = false;
    listeners.forEach((f) => f());
    assert.deepEqual(seen, [true, false]);
    off();
    assert.equal(listeners.size, 0, 'a escuta fica desligada');
    // Num servidor (sem window) o hook renderiza a grelha.
    assert.ok(!/bank-choice-compact/.test(renderPage(BankChoice, props())));
});

const TAB_BANKS = ['ATUAL', 'CGD', 'BPI', 'SANTANDER'];
const tabsTree = (extra = {}) => mod.CompactTabs({
    banks: TAB_BANKS, active: 1, selectedBankName: null, highlighted: null, onSelect() {}, focusTab() {}, ...extra,
});
const tablistOf = (tree) => find(tree, (n) => n.props.role === 'tablist')[0];

test('só o separador ativo leva a ref que o traz à vista; o clique seleciona o seu banco', () => {
    const picks = [];
    const tabs = find(tabsTree({ onSelect: (n) => picks.push(n) }), (n) => n.props.role === 'tab');
    assert.equal(tabs.length, 4);
    assert.deepEqual(tabs.map((t) => t.ref === mod.scrollTabIntoView), [false, true, false, false]);
    tabs[3].props.onClick();
    assert.deepEqual(picks, [3]);
});

test('scrollTabIntoView mexe só no scroll do tablist e deixa o separador (com margem) à vista', () => {
    const mk = (offsetLeft, scrollLeft) => {
        const list = { scrollLeft, clientWidth: 300 };
        const el = { parentElement: list, offsetLeft, offsetWidth: 100, scrollIntoView() { throw new Error('não pode mexer na página'); } };
        return { list, el };
    };
    const inView = ({ list, el }) => el.offsetLeft >= list.scrollLeft && el.offsetLeft + el.offsetWidth <= list.scrollLeft + list.clientWidth;
    const right = mk(500, 0);
    mod.scrollTabIntoView(right.el);
    assert.ok(inView(right), 'separador à direita fica à vista');
    assert.equal(right.list.scrollLeft, 500 + 100 + mod.TAB_SCROLL_MARGIN - 300, 'com margem para o anel');
    const left = mk(20, 200);
    mod.scrollTabIntoView(left.el);
    assert.ok(inView(left), 'separador à esquerda fica à vista');
    assert.equal(left.list.scrollLeft, 20 - mod.TAB_SCROLL_MARGIN);
    const ok = mk(50, 0);
    mod.scrollTabIntoView(ok.el);
    assert.equal(ok.list.scrollLeft, 0, 'já visível: não mexe');
    mod.scrollTabIntoView(null);
    mod.scrollTabIntoView({});
});

test('teclado no tablist: Home/End/setas mudam o ativo, o foco e fazem preventDefault; depois o separador está à vista', () => {
    const state = { active: 1, focus: null, prevented: 0 };
    const list = { scrollLeft: 0, clientWidth: 260 };
    const press = (key) => {
        const tl = tablistOf(tabsTree({ active: state.active, onSelect: (n) => { state.active = n; }, focusTab: (n) => { state.focus = n; } }));
        tl.props.onKeyDown({ key, preventDefault: () => { state.prevented++; } });
        // O separador que passa a ativo é trazido à vista (ref do JSX).
        const tab = find(tabsTree({ active: state.active }), (n) => n.props.role === 'tab')[state.active];
        tab.ref({ parentElement: list, offsetLeft: state.active * 130, offsetWidth: 120 });
        return state.active;
    };
    const expect = (key, idx) => {
        const before = state.prevented;
        assert.equal(press(key), idx, key);
        assert.equal(state.focus, idx, `${key}: foco`);
        assert.equal(state.prevented, before + 1, `${key}: preventDefault`);
        assert.ok(idx * 130 >= list.scrollLeft && idx * 130 + 120 <= list.scrollLeft + list.clientWidth, `${key}: separador fora do tablist`);
    };
    expect('ArrowRight', 2);
    expect('End', 3);
    expect('ArrowRight', 0);
    expect('ArrowLeft', 3);
    expect('Home', 0);
    const before = state.prevented;
    press('Tab');
    assert.equal(state.prevented, before, 'outras teclas não são engolidas');
    assert.equal(state.active, 0);
});

test('tablist: margem para o anel de foco (pt-1 px-1) e relative para o offsetLeft', () => {
    const html = renderPage(mod.CompactTabs, { banks: TAB_BANKS, active: 0, onSelect() {} });
    assert.match(html, /role="tablist"[^>]*class="[^"]*\brelative\b[^"]*\bpt-1 px-1\b/);
});

test('separador inicial e setas', () => {
    const banks = ['ATUAL', 'CGD', 'BPI'];
    assert.equal(mod.compactDefaultIndex(banks, 'BPI', () => false), 2);
    assert.equal(mod.compactDefaultIndex(banks, null, (b) => b === 'CGD' || b === 'BPI'), 1);
    assert.equal(mod.compactDefaultIndex(banks, null, () => false), 0);
    assert.equal(mod.nextTabIndex('ArrowRight', 2, 3), 0);
    assert.equal(mod.nextTabIndex('ArrowLeft', 0, 3), 2);
    assert.equal(mod.nextTabIndex('Home', 2, 3), 0);
    assert.equal(mod.nextTabIndex('End', 0, 3), 2);
    assert.equal(mod.nextTabIndex('a', 0, 3), null);
});

// ---- Mapa interno ----------------------------------------------------------
const detail = await loadPageModule('ProcessManagement/Detail.jsx');
const mapHtml = renderPage(detail.SimulationMapCard, {
    processId: '1', proposalId: 1, canEdit: true,
    initialScenarios: [{
        index: 0, type: 'fixa', loan_amount: '100000,00€',
        banks: Array.from({ length: 8 }, (_, i) => ({ bank_name: `BANCO${i}`, prestacao: '300,00€', spread: '1,0', tan: '3,0' })),
    }],
});

// Profundidade de cada linha da grelha em relação ao invólucro.
function gridRowDepths(html) {
    const start = html.indexOf('data-testid="sim-map-scroll"');
    const re = /<(\/?)([a-zA-Z0-9]+)([^>]*)>/g;
    re.lastIndex = start;
    const VOID = new Set(['input', 'br', 'img', 'hr']);
    const stack = [];
    const rows = [];
    let m;
    while ((m = re.exec(html))) {
        const [, close, tag, attrs] = m;
        if (close) { stack.pop(); if (stack.length === 0) break; continue; }
        if (VOID.has(tag) || /\/$/.test(attrs)) continue;
        if (/style="grid-template-columns/.test(attrs)) {
            rows.push({ depth: stack.length, label: plain(html.slice(re.lastIndex, re.lastIndex + 400)).slice(0, 60) });
        }
        stack.push(tag);
    }
    return rows;
}

test('mapa interno: contentor com scroll próprio, regra da 1.ª coluna e cabeçalho fixo', () => {
    assert.match(mapHtml, /data-testid="sim-map-scroll" class="[^"]*overflow-auto[^"]*max-h-\[75vh\]/);
    assert.match(mapHtml, /\[&amp;_\.grid&gt;\*:first-child\]:sticky/);
    assert.match(mapHtml, /\[&amp;_\.grid&gt;\*:first-child\]:bg-white/);
    // A faixa do padding: ::before branco que também recebe o clique (mobile e sm).
    assert.match(mapHtml, /\[&amp;_\.grid&gt;\*:first-child\]:before:absolute/);
    assert.match(mapHtml, /\[&amp;_\.grid&gt;\*:first-child\]:before:right-full/);
    assert.match(mapHtml, /\[&amp;_\.grid&gt;\*:first-child\]:before:w-4/);
    assert.match(mapHtml, /sm:\[&amp;_\.grid&gt;\*:first-child\]:before:w-6/);
    assert.match(mapHtml, /\[&amp;_\.grid&gt;\*:first-child\]:before:bg-white/);
    assert.ok(!/shadow-\[-1rem/.test(mapHtml), 'a sombra só pinta; não recebe o clique');
    assert.match(mapHtml, /class="grid [^"]*sticky top-0 z-20 bg-white" style="grid-template-columns/);
    // A largura mínima inclui os 8 espaços entre colunas: 160 + 8*130 + 8*16.
    assert.match(mapHtml, /style="min-width:1328px"/);
});

test('mapa interno: TODAS as linhas da grelha (Spread, TAN, estrutura incluídas) são filhas diretas do invólucro', () => {
    const rows = gridRowDepths(mapHtml);
    assert.ok(rows.length >= 8, `poucas linhas: ${rows.length}`);
    const labels = rows.map((r) => r.label).join(' | ');
    for (const l of ['Spread', 'TAN']) assert.ok(labels.includes(l), `falta a linha ${l}: ${labels}`);
    const nested = rows.filter((r) => r.depth !== 1);
    assert.deepEqual(nested.map((r) => r.label), [], 'linhas fora do invólucro não ficam com a 1.ª coluna fixa');
    // O cabeçalho usa padding (não margem) em baixo: a margem deixava uma faixa sem fundo.
    assert.ok(!/mb-3 pt-1 sticky/.test(mapHtml));
});

console.log(`${passed} passed`);
