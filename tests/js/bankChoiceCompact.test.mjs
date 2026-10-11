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

test('separador ativo é trazido à vista (e não rebenta sem scrollIntoView)', () => {
    const calls = [];
    mod.scrollTabIntoView({ scrollIntoView: (o) => calls.push(o) });
    assert.deepEqual(calls, [{ inline: 'nearest', block: 'nearest' }]);
    mod.scrollTabIntoView({});
    mod.scrollTabIntoView(null);
    // O separador ativo (e só ele) leva a ref no JSX.
    const tree = BankChoice.toString();
    assert.match(tree, /ref: bi === mi \? scrollTabIntoView : void 0/);
});

test('teclado no tablist: setas/Home/End mudam o separador ativo e o foco', () => {
    const state = { idx: 1, focus: null, prevented: 0 };
    const press = (key) => mod.handleTabKey({ key, preventDefault: () => state.prevented++ }, state.idx, 4,
        (n) => { state.idx = n; }, (n) => { state.focus = n; });
    assert.equal(press('ArrowRight'), true);
    assert.deepEqual([state.idx, state.focus], [2, 2]);
    press('End');
    assert.deepEqual([state.idx, state.focus], [3, 3]);
    press('ArrowRight');
    assert.deepEqual([state.idx, state.focus], [0, 0]);
    press('Home');
    press('ArrowLeft');
    assert.deepEqual([state.idx, state.focus], [3, 3]);
    const before = state.prevented;
    assert.equal(press('Tab'), false);
    assert.equal(state.prevented, before, 'outras teclas não são engolidas');
    // E o tablist está ligado ao handler.
    assert.match(BankChoice.toString(), /onKeyDown: onTabKey/);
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
    assert.match(mapHtml, /shadow-\[-1rem_0_0_0_#fff\]/);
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
