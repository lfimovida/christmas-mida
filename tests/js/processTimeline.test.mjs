// LF-100452 — a lógica pura da timeline do processo: o pedido que sai dos
// filtros, a memória por utilizador e a fusão de páginas.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import {
    DEFAULT_FILTERS, activeFilterCount, anchorFilters, appendPage, buildParams, hashAnchor, noteClientLabel, loadFilters, mergeFresh, noteAudience, periodRange, saveFilters,
} from '../../resources/js/lib/processTimeline.js';

let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }
const memory = () => { const m = new Map(); return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => m.set(k, v), m }; };
const NOW = new Date(2026, 9, 2, 12, 0, 0); // 2 de outubro de 2026

test('sem filtros o pedido não leva nada', () => {
    assert.deepStrictEqual(buildParams(DEFAULT_FILTERS, NOW), {});
});

test('LF-1646: «WhatsApp» traz também o consentimento dado/retirado', () => {
    assert.deepStrictEqual(buildParams({ ...DEFAULT_FILTERS, source: 'whatsapp' }, NOW), { sources: ['whatsapp', 'whatsapp_consent'] });
});

test('cada filtro vira o seu parâmetro; só a fonte escolhida vai como lista', () => {
    const p = buildParams({ ...DEFAULT_FILTERS, source: 'email', direction: 'in', person: '7', q: '  IBAN ' }, NOW);
    // LF-1469: «Emails» junta a caixa, os emails ao cliente e as respostas pelo link.
    assert.deepStrictEqual(p, { sources: ['email', 'client_email', 'client_reply'], direction: 'in', person: '7', q: 'IBAN' });
    // LF-1628: «Automáticos» também traz a entrada e a saída do robô dos portais
    assert.deepStrictEqual(buildParams({ ...DEFAULT_FILTERS, source: 'platform' }, NOW), { sources: ['platform', 'portal_robot'] });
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

test('os hashes dos cartões antigos (sino do WhatsApp, Email dos processos) levam à timeline', () => {
    assert.deepStrictEqual(hashAnchor('#conversa-whatsapp'), { key: '', source: 'whatsapp' });
    assert.deepStrictEqual(hashAnchor('#email-do-processo'), { key: '', source: 'email' });
    assert.deepStrictEqual(hashAnchor('#email-42'), { key: 'email:42', source: 'email' });
    assert.strictEqual(hashAnchor('#outra-coisa'), null);
    assert.strictEqual(hashAnchor(''), null);
    // sem email concreto, a fonte do hash vira o filtro; com ele, os filtros ficam limpos
    assert.strictEqual(anchorFilters(hashAnchor('#conversa-whatsapp')).source, 'whatsapp');
    assert.strictEqual(anchorFilters(hashAnchor('#email-do-processo')).source, 'email');
    assert.strictEqual(anchorFilters(hashAnchor('#email-42')).source, 'all');
    assert.strictEqual(anchorFilters(null).source, 'all');
});

test('a página da timeline trata mesmo esses hashes (e o sino e o email ainda os geram)', () => {
        const jsx = readFileSync(new URL('../../resources/js/Components/ProcessManagement/ProcessTimeline.jsx', import.meta.url), 'utf8');
    assert.ok(jsx.includes('hashAnchor(window.location.hash)') && jsx.includes('anchorFilters(anchor)'));
    assert.ok(jsx.includes('timeline-do-processo'), 'sem linhas, desce ao cartão');
    const bell = readFileSync(new URL('../../resources/js/Pages/Notifications/Index.jsx', import.meta.url), 'utf8');
    assert.ok(bell.includes("'#conversa-whatsapp'"));
    // LF-100454: o link «abrir o processo» de um email vive agora na página Email (MailboxController).
    const ctrl = readFileSync(new URL('../../app/Http/Controllers/MailboxController.php', import.meta.url), 'utf8');
    assert.ok(ctrl.includes('#email-do-processo'));
});

test('notas ao cliente têm o seu rótulo; as internas não', () => {
    const note = (direction, channels) => ({ source: 'note', direction, meta: { delivery_channels: channels } });
    assert.strictEqual(noteClientLabel(note('out', ['email', 'site'])), 'Nota ao cliente (Email)');
    assert.strictEqual(noteClientLabel(note('out', ['whatsapp', 'email'])), 'Nota ao cliente (WhatsApp/Email)');
    assert.strictEqual(noteClientLabel(note('internal', ['site'])), null);
    assert.strictEqual(noteClientLabel({ source: 'whatsapp', direction: 'out', meta: {} }), null);
});

console.log(`${passed} testes`);
