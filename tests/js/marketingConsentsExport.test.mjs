// LF-1141 — o botão «Exportar CSV» de Admin → Consentimentos de Marketing:
// só aparece a quem o servidor diz que pode exportar (can.export) e leva os
// filtros APLICADOS da página (os do URL), sem chaves vazias.
//
//   node --test tests/js/marketingConsentsExport.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadPageModule } from './renderPage.mjs';

const mod = await loadPageModule('Admin/MarketingConsents.jsx');
// Depois do renderPage (que define um route() inerte): este diz os parâmetros.
globalThis.route = (name, params) => `/__route__/${name}${params && Object.keys(params).length ? '?' + new URLSearchParams(params) : ''}`;
const Page = mod.default;
const props = (over = {}) => ({
    auth: { user: { id: 1, name: 'CEO', roles: ['CEO'] } },
    consents: { data: [], links: [] },
    filters: { search: 'joao', status: 'active' },
    stats: {},
    ...over,
});

test('exportParams leva só os filtros preenchidos', () => {
    assert.deepEqual(mod.exportParams({ search: 'a@b.pt', status: 'active' }), { search: 'a@b.pt', status: 'active' });
    assert.deepEqual(mod.exportParams({ search: '', status: '' }), {});
    assert.deepEqual(mod.exportParams(undefined), {});
});

test('com can.export, o link leva os filtros aplicados', () => {
    const html = renderToStaticMarkup(React.createElement(Page, props({ can: { export: true } })));
    assert.match(html, /Exportar CSV/);
    assert.match(html, /href="\/__route__\/admin\.marketing-consents\.export\?search=joao&amp;status=active"/);
});

test('sem can.export (Diretor de Marketing), não há botão', () => {
    const html = renderToStaticMarkup(React.createElement(Page, props({ can: { export: false } })));
    assert.match(html, /Consentimentos de Marketing/, 'âncora: a página desenhou');
    assert.doesNotMatch(html, /Exportar CSV/);
    assert.doesNotMatch(html, /marketing-consents\.export/);
});
