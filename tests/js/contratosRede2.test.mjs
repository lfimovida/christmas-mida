// LF-1701 (Plataforma 2.0, D9, página 1) — «Contratos dos consultores» 2.0.
// Indicadores a partir das contagens do servidor; «O que fazer primeiro» só
// com alguém para tratar; mudar estado/cargo/nome tira o foco; a produção
// «—» sem apólices nem escrituras; a página desenha tabela + cartões com o
// cargo no singular e o código; sem «Enviar para assinatura».
//
//   node --test tests/js/contratosRede2.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadModule } from './renderPage.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const stub = (f) => resolve(here, 'stubs', f);

const inertiaStub = `import React from 'react';
export const Link = ({ href, children, ...p }) => React.createElement('a', { href, ...p }, children);
export const Head = ({ title }) => React.createElement('title', null, title);
export const router = { on() { return () => {}; }, get() {}, post() {}, reload() {} };
export const usePage = () => ({ props: { auth: { user: { id: 1, roles: ['CEO'] } } }, url: '/painel/consulta-contratos' });`;

globalThis.route = (name, id) => (id === undefined ? `/${name}` : `/${name}/${id}`);

const options = {
    inertiaStub,
    replaceModules: { 'Layouts/AuthenticatedLayout': stub('PassThroughLayoutStub.jsx') },
};

const model = await loadModule('Components/ConsultantContracts/v2/contractsModel.js', options);
const page = await loadModule('Pages/ConsultantContracts/IndexV2.jsx', options);
const { formatMoneyPt } = await loadModule('lib/formatPt.js', options);
const money = (v) => formatMoneyPt(Number(v) || 0);

const TILES = {
    roles: [
        { role: 'Consultant', label: 'Consultores', finalizados: 1, total: 382 },
        { role: 'TeamDirector', label: 'Diretores de Equipa', finalizados: 6, total: 6 },
        { role: 'JuniorDistrictDirector', label: 'Diretores Distritais Júnior', finalizados: 0, total: 0 },
    ],
    production_no_contract: 42,
    rejeitados: 3,
    library_total: 390,
};

const row = (id, extra = {}) => ({
    id, name: `Pessoa ${id} Exemplo`, agent_code: String(1300 + id), role: 'Consultant', role_label: 'Consultores',
    status: 'pendente', has_file: false, production_api: 0, production_policies: 0, production_deeds: 0, ...extra,
});

test('indicadores: «N de M» por cargo, nota por finalizar, e o de produção', () => {
    const t = model.kpiTiles(TILES);
    assert.deepEqual(t.map((x) => x.value), ['1 de 382', '6 de 6', '0 de 0', '42']);
    assert.equal(t[0].label, 'Consultores com contrato');
    assert.equal(t[0].note, '381 por finalizar');
    assert.equal(t[1].note, 'todos finalizados');
    assert.equal(t[2].note, 'ninguém com este cargo');
    assert.equal(t[3].note, 'sem contrato finalizado');
    assert.equal(model.kpiTiles({}).length, 1, 'sem cargos, só o de produção (nada inventado)');
});

test('«O que fazer primeiro»: só regras com alguém, e com o filtro certo', () => {
    const items = model.firstThings(TILES);
    assert.deepEqual(items.map((i) => i.key), ['producao-sem-contrato', 'rejeitados']);
    assert.deepEqual(items[0].query, { foco: 'producao-sem-contrato' });
    assert.deepEqual(items[1].query, { estado: 'rejeitado' });
    assert.equal(model.firstThings({ ...TILES, rejeitados: 1 })[1].title, '1 contrato rejeitado');
    assert.deepEqual(model.firstThings({ production_no_contract: 0, rejeitados: 0 }), []);
});

test('listQuery: vazios saem; mudar estado/cargo/nome tira o foco; o foco explícito fica', () => {
    const f = { nome: 'ana', estado: null, cargo: 'Consultant', foco: 'producao-sem-contrato' };
    assert.deepEqual(model.listQuery(f, {}), { nome: 'ana', cargo: 'Consultant', foco: 'producao-sem-contrato' });
    assert.deepEqual(model.listQuery(f, { estado: 'pendente' }), { nome: 'ana', estado: 'pendente', cargo: 'Consultant' });
    assert.deepEqual(model.listQuery(f, { cargo: null }), { nome: 'ana' });
    assert.deepEqual(model.listQuery({}, { estado: null, cargo: null, foco: 'producao-sem-contrato' }), { foco: 'producao-sem-contrato' });
    assert.deepEqual(model.listQuery(f, { foco: null }), { nome: 'ana', cargo: 'Consultant' });
});

test('produção: € das apólices, escrituras à parte, «—» sem nada', () => {
    assert.deepEqual(model.productionText(row(1), money), { main: '—', sub: null, empty: true });
    const both = model.productionText(row(1, { production_api: 1240, production_policies: 2, production_deeds: 1 }), money);
    assert.equal(both.main, money(1240));
    assert.equal(both.sub, '+ 1 escritura');
    assert.equal(model.productionText(row(1, { production_deeds: 2 }), money).main, '2 escrituras');
});

test('cargo no singular, iniciais, estado desconhecido neutro', () => {
    assert.equal(model.roleSingular({ role: 'JuniorDistrictDirector' }), 'Diretor Distrital Júnior');
    assert.equal(model.roleSingular({ role: 'X', role_label: 'Outro' }), 'Outro');
    assert.equal(model.initials('Ana Maria Ribeiro'), 'AR');
    assert.equal(model.initials(''), '?');
    assert.deepEqual(model.statusPill('finalizado'), { label: 'Finalizado', tone: 'positive' });
    assert.equal(model.statusPill('outro').tone, 'neutral');
});

const PROPS = {
    consultants: [row(1, { production_api: 1240, production_policies: 1 }), row(2, { role: 'TeamDirector', role_label: 'Diretores de Equipa', status: 'finalizado', agent_code: null })],
    counts: { total: 390, finalizado: 7, pendente: 380, rejeitado: 3 },
    tiles: TILES,
    filters: { nome: '', estado: null, cargo: null, foco: null },
    statuses: ['finalizado', 'pendente', 'rejeitado'],
    roles: [{ value: 'Consultant', label: 'Consultores' }],
};

test('página: indicadores, tabela e cartões, ligação à ficha, sem assinatura digital', () => {
    const html = renderToStaticMarkup(React.createElement(page.default, PROPS));
    assert.match(html, /<title>Contratos dos consultores<\/title>/);
    for (const v of ['1 de 382', '6 de 6', '>42<']) assert.ok(html.includes(v), v);
    assert.ok(html.includes('data-testid="contratos-v2-tabela"'));
    assert.ok(html.includes('data-testid="contratos-v2-cartoes"'));
    assert.ok(html.includes('href="/consultant-contracts.show/1"'));
    assert.ok(html.includes('Diretor de Equipa'), 'cargo no singular');
    assert.ok(html.includes('1301'), 'código do consultor');
    assert.ok(html.includes(money(1240)));
    assert.ok(html.includes('2 de 390 pessoas'));
    assert.ok(html.includes('42 com produção e sem contrato'));
    assert.ok(!/assinatura/i.test(html.replace(/assinatura digital/gi, '')), 'sem «Enviar para assinatura»');
    assert.ok(!html.includes('@'), 'a lista 2.0 não mostra emails');
});

test('página: foco mostra o aviso e nenhum chip de estado fica ativo', () => {
    const html = renderToStaticMarkup(React.createElement(page.default, { ...PROPS, filters: { ...PROPS.filters, foco: 'producao-sem-contrato' } }));
    assert.ok(html.includes('A ver quem tem produção este mês'));
    assert.ok(!html.includes('aria-pressed="true"'));
});

test('página: lista vazia e nada por tratar', () => {
    const html = renderToStaticMarkup(React.createElement(page.default, { ...PROPS, consultants: [], tiles: { ...TILES, production_no_contract: 0, rejeitados: 0 } }));
    assert.ok(html.includes('Ninguém encontrado com estes filtros.'));
    assert.ok(html.includes('Nada por tratar'));
});
