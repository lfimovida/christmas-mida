// LF-100576 — «Aprovar»/«Rejeitar» e o separador «Pendentes» da Gestão de
// Imóveis seguem o que o servidor diz (`canManageHouses`, HousePolicy), não
// listas de papéis escritas na página. Antes, o CEO via as casas pendentes e
// não tinha botões, embora o servidor o deixasse aprovar.
//
// Correr: `node tests/js/housesApproveButtonsFollowServer.test.mjs`
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const Index = await loadPage('Admin/Houses/Index.jsx');
const Edit = await loadPage('Admin/Houses/Edit.jsx');

const userWith = (role, id = 1) => ({ id, name: 'Pessoa Teste', roles: [{ name: role }] });

const pendingHouse = {
    id: 9, title: 'Casa pendente', listing_type: 'buy', location: 'Rua de Teste 1', city: 'Tomar',
    district: null, property_type: 'T2', price: 185000, bedrooms: 2, bathrooms: 1, area: 84,
    status: 'pending', is_active: false, agent_id: 50, agent: null, main_image: null,
    created_at: '2026-10-29T10:00:00Z', pending_changes: null,
    images: [], documents: [],
};

const listHtml = (role, canManageHouses) => {
    const auth = { user: userWith(role) };
    // The list opens on «Ativas»; a pending house only shows there when it is
    // also active, which is enough to see the action buttons of its card.
    const house = { ...pendingHouse, is_active: true, status: 'approved' };
    return plain(renderPage(Index, {
        auth,
        houses: [house, { ...pendingHouse, id: 10 }],
        agents: [],
        canManageHouses,
    }));
};

const editHtml = (role, canManageHouses) => plain(renderPage(Edit, {
    auth: { user: userWith(role) },
    house: { ...pendingHouse, pending_changes: { description: { old: 'a', new: 'b' } } },
    agents: [],
    canManageHouses,
}));

test('o CEO, que o servidor deixa aprovar, vê «Aprovar» e «Rejeitar» na ficha de uma casa pendente', () => {
    const out = editHtml('CEO', true);

    assert.ok(out.includes('Aprovar'), 'a ficha tem de mostrar «Aprovar» ao CEO');
    assert.ok(out.includes('Rejeitar'));
});

test('o CEO vê o separador «Pendentes» na lista de casas', () => {
    assert.ok(listHtml('CEO', true).includes('Pendentes ('));
});

test('o Diretor de Operações, que aprova, também vê o separador «Pendentes»', () => {
    assert.ok(listHtml('OperationsDirector', true).includes('Pendentes ('));
});

test('quem o servidor não deixa gerir não vê «Aprovar», qualquer que seja o nome do papel', () => {
    // A role name alone no longer grants the buttons: the server's answer does.
    assert.ok(!editHtml('MarketingDirector', false).includes('Aprovar'));
});

test('o agente continua sem «Aprovar» na ficha da sua casa', () => {
    assert.ok(!editHtml('RealEstateAgent', false).includes('Aprovar'));
});

console.log(`\n${passed} tests passed`);
