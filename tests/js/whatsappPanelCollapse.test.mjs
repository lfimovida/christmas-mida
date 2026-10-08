// LF-1477 — o painel «Conversa WhatsApp» minimiza-se: por omissão recolhido
// acima de 10 mensagens, expandido até 10; a preferência dá a volta ao
// localStorage; mensagem nova com o painel fechado só acende o selo.
import test from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import {
    WHATSAPP_COLLAPSE_THRESHOLD, defaultCollapsed, loadCollapsed, saveCollapsed, unseenInbound, whatsappPanelKey,
    groupRuns, groupBlocksByDay, unseenRunInbound, markSeen,
} from '../../resources/js/lib/whatsappPanel.js';

const memory = () => { const m = new Map(); return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => m.set(k, v), m }; };

test('limite: recolhido com mais de 10 mensagens, expandido com 10 ou menos', () => {
    assert.strictEqual(WHATSAPP_COLLAPSE_THRESHOLD, 10);
    assert.strictEqual(defaultCollapsed(11), true);
    assert.strictEqual(defaultCollapsed(10), false);
    assert.strictEqual(defaultCollapsed(0), false);
    assert.strictEqual(loadCollapsed(memory(), 7, 25), true);
    assert.strictEqual(loadCollapsed(memory(), 7, 10), false);
});

test('a preferência dá a volta: gravar e reler, para todos os processos do mesmo utilizador', () => {
    const s = memory();
    saveCollapsed(s, 7, false); // utilizador expande uma conversa longa
    assert.strictEqual(loadCollapsed(s, 7, 40), false);
    saveCollapsed(s, 7, true); // e recolhe uma curta
    assert.strictEqual(loadCollapsed(s, 7, 3), true);
    assert.strictEqual(loadCollapsed(s, 8, 3), false, 'outro utilizador não herda');
    assert.notStrictEqual(whatsappPanelKey(7), whatsappPanelKey(8));
});

test('sem localStorage (ou a falhar) vale o valor por omissão e nada rebenta', () => {
    const broken = { getItem() { throw new Error('x'); }, setItem() { throw new Error('x'); } };
    assert.strictEqual(loadCollapsed(broken, 1, 30), true);
    assert.strictEqual(loadCollapsed(null, 1, 2), false);
    saveCollapsed(broken, 1, true);
    saveCollapsed(null, 1, true);
});

test('valor por omissão nunca é gravado; lixo no storage é ignorado', () => {
    const s = memory();
    loadCollapsed(s, 1, 30);
    assert.strictEqual(s.m.size, 0);
    s.setItem(whatsappPanelKey(1), '{lixo');
    assert.strictEqual(loadCollapsed(s, 1, 30), true);
});

test('selo: só conta recebidas que o utilizador ainda não viu', () => {
    const logs = [{ id: 1, direction: 'inbound' }, { id: 2, direction: 'outbound' }, { id: 3, direction: 'inbound' }];
    assert.strictEqual(unseenInbound(logs, new Set([1, 2, 3])), 0);
    assert.strictEqual(unseenInbound(logs, new Set([1, 2])), 1);
    assert.strictEqual(unseenInbound([...logs, { id: 4, direction: 'outbound' }], new Set([1, 2, 3])), 0);
});

test('o cartão usa a lib, mostra «N mensagens» e nunca se expande sozinho', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/ProcessManagement/Detail.jsx', import.meta.url), 'utf8');
    const card = src.slice(src.indexOf('function WhatsAppLogCard'), src.indexOf('// DEV-ONLY card'));
    assert.match(card, /loadCollapsed\(/);
    assert.match(card, /saveCollapsed\(/);
    assert.match(card, /mensagens/);
    assert.match(card, /aria-expanded=\{!panelCollapsed\}/);
    // setPanelCollapsed só é chamado no clique (togglePanel): nenhum efeito o abre.
    assert.strictEqual((card.match(/setPanelCollapsed\(/g) || []).length, 1);
});

// ---- ronda 2: o bloco dentro da timeline única ----
const wa = (n, direction = 'in', day = '2026-10-08') => ({ key: `whatsapp:${n}`, source: 'whatsapp', direction, day });
const other = (source, n, day = '2026-10-08') => ({ key: `${source}:${n}`, source, direction: 'out', day });

test('timeline: WhatsApp consecutivo forma um bloco; nota ou email pelo meio parte-o', () => {
    const items = [wa(5), wa(4), other('note', 1), wa(3), wa(2), other('email', 1), wa(1)];
    const blocks = groupRuns(items);
    assert.deepStrictEqual(blocks.map((b) => b.kind), ['run', 'entry', 'run', 'entry', 'entry']);
    assert.deepStrictEqual(blocks[0].items.map((i) => i.key), ['whatsapp:5', 'whatsapp:4']);
    assert.deepStrictEqual(blocks[2].items.map((i) => i.key), ['whatsapp:3', 'whatsapp:2']);
    // a mensagem sozinha continua entrada normal, e a ordem nunca muda
    assert.strictEqual(blocks[4].item.key, 'whatsapp:1');
    assert.deepStrictEqual(blocks.flatMap((b) => (b.kind === 'run' ? b.items : [b.item])).map((i) => i.key), items.map((i) => i.key));
});

test('timeline: separador de dias pelo dia da mensagem mais recente do bloco', () => {
    const groups = groupBlocksByDay(groupRuns([wa(3, 'in', '2026-10-08'), wa(2, 'in', '2026-10-07'), other('note', 1, '2026-10-07')]));
    assert.deepStrictEqual(groups.map((g) => g.day), ['2026-10-08', '2026-10-07']);
    assert.strictEqual(groups[0].blocks[0].kind, 'run');
});

test('timeline: o limite dos 10 aplica-se ao tamanho do bloco', () => {
    const eleven = Array.from({ length: 11 }, (_, i) => wa(11 - i));
    assert.strictEqual(loadCollapsed(memory(), 1, groupRuns(eleven)[0].items.length), true);
    assert.strictEqual(loadCollapsed(memory(), 1, groupRuns(eleven.slice(1))[0].items.length), false);
});

test('timeline: selo só para recebidas novas por cima do que já se viu', () => {
    const seen = new Set(['whatsapp:3', 'whatsapp:2']);
    assert.strictEqual(unseenRunInbound([wa(3), wa(2)], seen), 0);
    assert.strictEqual(unseenRunInbound([wa(5), wa(4, 'out'), wa(3), wa(2)], seen), 1);
    assert.strictEqual(unseenRunInbound([wa(3), wa(2), wa(1)], seen), 0); // «Mais antigos» não acende
});

test('timeline: a chave do bloco não muda com «Mais antigos» nem com mensagem nova', () => {
    const base = [other('note', 9), wa(5), wa(4), other('email', 1), wa(3), wa(2)];
    const keys = (items) => groupRuns(items).filter((b) => b.kind === 'run').map((b) => b.key);
    const before = keys(base);
    assert.strictEqual(new Set(before).size, 2);
    assert.deepStrictEqual(keys([...base, wa(1)]), before, 'mais antigos');
    assert.deepStrictEqual(keys([wa(6), ...base]), before, 'mensagem nova no topo');
});

test('timeline: «vistas» são globais por mensagem; juntar dois blocos não volta a contar lidas', () => {
    const seen = new Set();
    markSeen([wa(5), wa(4)], seen); // bloco A visto ao montar
    markSeen([wa(3), wa(2)], seen); // bloco B visto ao montar
    // filtro «WhatsApp»: A e B juntam-se num só bloco
    assert.strictEqual(unseenRunInbound([wa(5), wa(4), wa(3), wa(2)], seen), 0);
    assert.strictEqual(unseenRunInbound([wa(6), wa(5), wa(4), wa(3), wa(2)], seen), 1);
});

test('timeline: «aberto nesta visita» não depende do destaque nem grava', () => {
    const src = readFileSync(new URL('../../resources/js/Components/ProcessManagement/ProcessTimeline.jsx', import.meta.url), 'utf8');
    const run = src.slice(src.indexOf('function WhatsAppRun'), src.indexOf('function Entry('));
    assert.match(run, /const shut = collapsed && !visitOpen;/);
    assert.doesNotMatch(run, /pinned/);
    assert.strictEqual((run.match(/saveCollapsed\(/g) || []).length, 1); // só no toggle
});

test('timeline: o bloco nunca se abre sozinho e a caixa da LF-1469 não mudou', () => {
    const src = readFileSync(new URL('../../resources/js/Components/ProcessManagement/ProcessTimeline.jsx', import.meta.url), 'utf8');
    const run = src.slice(src.indexOf('function WhatsAppRun'), src.indexOf('function Entry('));
    assert.strictEqual((run.match(/setCollapsed\(/g) || []).length, 1);
    assert.match(run, /aria-expanded=\{!shut\}/);
    assert.match(src, /useCollapseMemory\("timeline"\)/);
});
