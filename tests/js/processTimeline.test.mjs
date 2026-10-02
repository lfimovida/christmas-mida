// LF-100452 — a lógica pura da timeline do processo: o pedido que sai dos
// filtros, a memória por utilizador e a fusão de páginas.
import assert from 'node:assert';
import {
    DEFAULT_FILTERS, activeFilterCount, appendPage, buildParams, loadFilters, mergeFresh, noteAudience, periodRange, saveFilters,
} from '../../resources/js/lib/processTimeline.js';

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }
const memory = () => { const m = new Map(); return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => m.set(k, v), m }; };
const NOW = new Date(2026, 9, 2, 12, 0, 0); // 2 de outubro de 2026

test('sem filtros o pedido não leva nada', () => {
    assert.deepStrictEqual(buildParams(DEFAULT_FILTERS, NOW), {});
});

test('cada filtro vira o seu parâmetro; só a fonte escolhida vai como lista', () => {
    const p = buildParams({ ...DEFAULT_FILTERS, source: 'email', direction: 'in', person: '7', q: '  IBAN ' }, NOW);
    assert.deepStrictEqual(p, { sources: ['email'], direction: 'in', person: '7', q: 'IBAN' });
    assert.deepStrictEqual(buildParams({ ...DEFAULT_FILTERS, source: 'lixo' }, NOW), {});
});

test('períodos: hoje, 7 dias (6 para trás) e 30 dias, a atravessar o fim do mês', () => {
    assert.deepStrictEqual(periodRange({ period: 'today' }, NOW), { from: '2026-10-02', to: '2026-10-02' });
    assert.deepStrictEqual(periodRange({ period: '7d' }, NOW), { from: '2026-09-26', to: '2026-10-02' });
    assert.deepStrictEqual(periodRange({ period: '30d' }, NOW), { from: '2026-09-03', to: '2026-10-02' });
});

test('datas escolhidas: um intervalo invertido perde o fim em vez de dar 422', () => {
    assert.deepStrictEqual(buildParams({ ...DEFAULT_FILTERS, period: 'custom', from: '2026-09-10', to: '2026-09-20' }, NOW), { from: '2026-09-10', to: '2026-09-20' });
    assert.deepStrictEqual(buildParams({ ...DEFAULT_FILTERS, period: 'custom', from: '2026-09-20', to: '2026-09-10' }, NOW), { from: '2026-09-20' });
});

test('contagem de filtros ativos ignora a fonte', () => {
    assert.strictEqual(activeFilterCount(DEFAULT_FILTERS), 0);
    assert.strictEqual(activeFilterCount({ ...DEFAULT_FILTERS, source: 'note' }), 0);
    assert.strictEqual(activeFilterCount({ ...DEFAULT_FILTERS, direction: 'in', period: '7d', q: 'x' }), 3);
});

test('os filtros guardam-se por utilizador e a pesquisa nunca', () => {
    const s = memory();
    saveFilters(11, { ...DEFAULT_FILTERS, source: 'whatsapp', direction: 'out', q: 'segredo' }, s);
    const mine = loadFilters(11, s);
    assert.strictEqual(mine.source, 'whatsapp');
    assert.strictEqual(mine.direction, 'out');
    assert.strictEqual(mine.q, '');
    // Um id de pessoa só vale no processo onde foi escolhido.
    saveFilters(11, { ...DEFAULT_FILTERS, person: '42' }, s);
    assert.strictEqual(loadFilters(11, s).person, '');
    saveFilters(11, { ...DEFAULT_FILTERS, source: 'whatsapp', direction: 'out' }, s);
    // Mesmo que alguém grave a pesquisa à mão, ao carregar ela não volta.
    s.setItem('lf:ui:timeline:v1:u11', JSON.stringify({ source: 'note', q: 'antigo' }));
    assert.strictEqual(loadFilters(11, s).q, '');
    assert.deepStrictEqual(loadFilters(12, s), DEFAULT_FILTERS, 'outro utilizador, outro estado');
});

test('memória corrompida ou com valores inventados volta ao padrão', () => {
    const s = memory();
    s.setItem('lf:ui:timeline:v1:u5', '{nao é json');
    assert.deepStrictEqual(loadFilters(5, s), DEFAULT_FILTERS);
    s.setItem('lf:ui:timeline:v1:u6', JSON.stringify({ source: 'admin', direction: 'x', period: 'ontem' }));
    assert.deepStrictEqual(loadFilters(6, s), DEFAULT_FILTERS);
    assert.deepStrictEqual(loadFilters(1, { getItem() { throw new Error('bloqueado'); } }), DEFAULT_FILTERS);
});

const item = (key, at) => ({ key, at });
test('a sondagem substitui o que cobre e mantém as páginas mais antigas já carregadas', () => {
    const existing = [item('a', '2026-10-02T10:00:00+01:00'), item('b', '2026-10-02T09:00:00+01:00'), item('c', '2026-10-01T09:00:00+01:00'), item('d', '2026-09-30T09:00:00+01:00')];
    const fresh = [item('n', '2026-10-02T11:00:00+01:00'), item('a', '2026-10-02T10:00:00+01:00')];
    assert.deepStrictEqual(mergeFresh(existing, fresh, true).map((i) => i.key), ['n', 'a', 'b', 'c', 'd']);
    // Sem mais páginas, a fresca é tudo o que existe: o apagado sai.
    assert.deepStrictEqual(mergeFresh(existing, fresh, false).map((i) => i.key), ['n', 'a']);
});

test('itens no MESMO segundo da fronteira da página fresca não se perdem', () => {
    const T = '2026-10-02T09:00:00+01:00';
    const existing = [item('note:4', T), item('note:3', T), item('note:2', T), item('note:1', T)];
    const fresh = [item('whatsapp:9', '2026-10-02T09:05:00+01:00'), item('note:4', T)];
    assert.deepStrictEqual(mergeFresh(existing, fresh, true).map((i) => i.key), ['whatsapp:9', 'note:4', 'note:3', 'note:2', 'note:1']);
});

test('juntar a página seguinte não repete itens deslocados por um evento novo', () => {
    assert.deepStrictEqual(appendPage([item('a', 1), item('b', 2)], [item('b', 2), item('c', 3)]).map((i) => i.key), ['a', 'b', 'c']);
});

test('«Para:» das notas segue o autor: o interlocutor interno depende de quem escreve', () => {
    assert.strictEqual(noteAudience('consultor', 'Consultor'), 'Gestora de Crédito');
    assert.strictEqual(noteAudience('consultor,cliente', 'Gestora de Crédito'), 'Consultor e Cliente');
    assert.strictEqual(noteAudience('ambos', 'CEO'), 'Consultor e Cliente');
    assert.strictEqual(noteAudience('consultor,cliente,parceiro', 'CEO'), 'Consultor, Cliente e Parceiro de Negócio');
    assert.strictEqual(noteAudience(null, 'CEO'), null);
});

console.log(`${passed} testes`);
