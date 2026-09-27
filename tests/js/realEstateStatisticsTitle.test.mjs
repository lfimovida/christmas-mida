// LF-100326 — a página de estatísticas do Imobiliário diz ao Gestor(a) de
// Imobiliário que os números são de TODOS os agentes (seesAllAgents, do
// servidor). O título estava na prop `header` do AuthenticatedLayout, que a
// ignora: o servidor mandava true e o texto nunca chegava ao DOM (validação em
// browser do PR #402). Renderiza-se a página real, com o layout real.
//
// Run: `node tests/js/realEstateStatisticsTitle.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

// O layout real toca em window/document durante o render; um mínimo inerte chega.
globalThis.window = {
    Laravel: {}, location: { origin: 'http://localhost', pathname: '/', search: '' },
    history: { state: {}, replaceState() {} }, addEventListener() {}, removeEventListener() {},
};
globalThis.document = {
    cookie: '', addEventListener() {}, removeEventListener() {},
    querySelector: () => null, getElementById: () => null,
    documentElement: { classList: { add() {}, remove() {}, contains: () => false } },
};

const statistics = {
    total_houses: 2, pending_houses: 1, approved_houses: 1,
    active_houses: 1, total_inquiries: 2, recent_inquiries: 1,
};
const auth = { user: { id: 1, name: 'Gestor Teste', roles: ['RealEstateManager'] } };

async function text(seesAllAgents) {
    const Page = await loadPage('RealEstateAgent/Statistics.jsx');
    return plain(renderPage(Page, { auth, statistics, seesAllAgents }));
}

test('o gestor vê «Estatísticas de todos os agentes» no DOM', async () => {
    const t = await text(true);
    // Âncora: a página renderizou mesmo (os números estão lá).
    assert.ok(t.includes('Total de Casas'), 'a página não renderizou');
    assert.ok(t.includes('Estatísticas de todos os agentes'), 'título do gestor ausente do DOM');
});

test('o agente vê só «Estatísticas», sem o título do gestor', async () => {
    const t = await text(false);
    assert.ok(t.includes('Total de Casas'), 'a página não renderizou');
    assert.ok(t.includes('Estatísticas'));
    assert.ok(!t.includes('de todos os agentes'));
});
