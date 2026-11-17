import assert from 'node:assert/strict';
import React from 'react';
import { fileURLToPath } from 'node:url';
import { loadPage } from './renderPage.mjs';
import { render, act, find } from './reactHarness.mjs';

const Page = await loadPage('Admin/PdeadsEligible.jsx', {
    aliases: {
        '@/Layouts/AuthenticatedLayout': fileURLToPath(new URL('./stubs/HomepageLayoutStub.jsx', import.meta.url)),
    },
});
const person = (id, name) => ({ id, name, course_on: '2025-01-01', expires_on: '2026-01-01', days_left: -1 });
const tree = render(React.createElement(Page, {
    auth: { user: {} },
    consultants: { data: [{ id: 99, name: 'Elegível independente' }] },
    renewals: {
        expired: [person(1, 'João Silva')],
        expiring: [person(2, 'Ana Santos')],
        undated: [person(3, 'José Costa')],
    },
}));
const text = (node) => node.text ?? (node.children ?? []).map(text).join('');
const change = (type, value) => act(() => find(tree, type).props.onChange({ target: { value } }));
let passed = 0;
function test(name, fn) { fn(); passed++; console.log('  ok -', name); }

try {
    test('todos mostra as três situações', () => {
        for (const name of ['João Silva', 'Ana Santos', 'José Costa']) assert.ok(text(tree).includes(name));
    });
    test('cada estado mostra apenas as pessoas correspondentes', () => {
        for (const [state, name] of [['expired', 'João Silva'], ['expiring', 'Ana Santos'], ['undated', 'José Costa']]) {
            change('select', state);
            for (const candidate of ['João Silva', 'Ana Santos', 'José Costa']) {
                assert.equal(text(tree).includes(candidate), candidate === name);
            }
        }
    });
    test('pesquisa ignora acentos, maiúsculas e espaços exteriores', () => {
        change('select', 'all');
        change('input', '  JOAO  ');
        assert.ok(text(tree).includes('João Silva'));
        assert.ok(!text(tree).includes('Ana Santos'));
    });
    test('pesquisa e estado combinam e explicam a ausência de resultados', () => {
        change('select', 'expiring');
        assert.ok(!text(tree).includes('João Silva'));
        assert.ok(text(tree).includes('Nenhuma pessoa corresponde à pesquisa.'));
        assert.ok(!text(tree).includes('Ninguém a expirar nesta janela.'));
    });
    test('limpar os filtros repõe as pessoas e preserva a lista de elegíveis', () => {
        change('input', '');
        change('select', 'all');
        for (const name of ['João Silva', 'Ana Santos', 'José Costa', 'Elegível independente']) assert.ok(text(tree).includes(name));
    });
} finally {
    tree.unmount();
}
console.log(`${passed} ok`);
