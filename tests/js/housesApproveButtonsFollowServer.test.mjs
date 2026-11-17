// LF-100576 — «Aprovar»/«Rejeitar» e o separador «Pendentes» da Gestão de
// Imóveis seguem o que o servidor diz (`canManageHouses`, HousePolicy), não
// listas de papéis escritas na página. Antes, o CEO via as casas pendentes e
// não tinha botões, embora o servidor o deixasse aprovar.
//
// Correr: `node tests/js/housesApproveButtonsFollowServer.test.mjs`
import assert from 'node:assert';
import React from 'react';
import { loadPage, renderPage, plain } from './renderPage.mjs';
import { render, act } from './reactHarness.mjs';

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

const listHtml = (role, canManageHouses) => plain(renderPage(Index, {
    auth: { user: userWith(role) },
    houses: [pendingHouse],
    agents: [],
    canManageHouses,
}));

// The list opens on «Ativas», where a pending house never shows: open the
// «Pendentes» tab as a person would, then read the card's buttons.
const textOf = (node) => (node.text ?? '') + (node.children ?? []).map(textOf).join(' ');
const findAll = (node, pred, acc = []) => {
    for (const child of node.children ?? []) {
        if (pred(child)) acc.push(child);
        findAll(child, pred, acc);
    }
    return acc;
};
// The real layout subscribes to window events in its effects; nothing fires here.
const listeners = { addEventListener() {}, removeEventListener() {}, dispatchEvent() { return true; } };
globalThis.window ??= { ...listeners, location: { href: 'http://localhost/', pathname: '/admin/imoveis', search: '' }, matchMedia: () => ({ matches: false, ...listeners }), innerWidth: 1440 };
globalThis.document ??= { ...listeners, body: { classList: { add() {}, remove() {} }, style: {} }, documentElement: { style: {} }, querySelector: () => null, cookie: '' };

const pendingTabText = (role, canManageHouses) => {
    const root = render(React.createElement(Index, {
        auth: { user: userWith(role) },
        houses: [pendingHouse],
        agents: [],
        canManageHouses,
    }));
    const tab = findAll(root, (n) => n.type === 'button' && /^\s*Pendentes/.test(textOf(n)))[0];
    assert.ok(tab, 'the «Pendentes» tab must exist for this profile');
    act(() => tab.props.onClick());

    return textOf(root);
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

test('no separador «Pendentes» da lista, o cartão da casa tem «Aprovar» e «Rejeitar» para o CEO', () => {
    const out = pendingTabText('CEO', true);

    assert.ok(out.includes('Casa pendente') || out.includes('Rua de Teste 1'), 'the pending house is listed');
    assert.ok(out.includes('Aprovar'), 'the card must offer «Aprovar» to the CEO');
    assert.ok(out.includes('Rejeitar'));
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
