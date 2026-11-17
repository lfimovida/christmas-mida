// LF-1628 — «Ver atualizações de estado»: the portal robot writes its entry and
// exit to the process history with no user (the platform wrote them). The
// modal must show those rows (it used to throw on `history.user.name`) and the
// time on a 24-hour clock (`hh` showed 14:03:27 as 02:03:27).
//
// Correr: `node tests/js/statusHistoryModalPlatformRows.test.mjs`.
import assert from 'node:assert';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const mod = await loadModule('Components/Proposals/Review/Modal/StatusHistoryModal.jsx', { stubModal: true });
const StatusHistoryModal = mod.default;
const render = (statusHistory) => renderToStaticMarkup(React.createElement(StatusHistoryModal, { isOpen: true, onClose() {}, statusHistory }));

test('a platform row (no user) renders as «Plataforma (automático)», next to a person\'s row', () => {
    const html = render([
        { created_at: '2026-11-06T14:03:27', description: 'Robô entrou no Portal das Finanças (titular Ana Sousa) às 06-11-2026 14:03:27.', status: { name: 'Documentos requisitados' }, user: null },
        { created_at: '2026-11-05T09:00:00', description: 'Pedido de documentos enviado.', status: { name: 'Documentos requisitados' }, user: { name: 'Marta Lopes', roles: [{ display_name: 'Gestora de Crédito' }] } },
    ]);
    assert.ok(html.includes('Plataforma (automático)'));
    assert.ok(html.includes('Robô entrou no Portal das Finanças'));
    assert.ok(html.includes('Marta Lopes (Gestora de Crédito)'));
});

test('the time is on a 24-hour clock', () => {
    const html = render([{ created_at: '2026-11-06T14:03:27', description: null, status: { name: 'X' }, user: null }]);
    assert.ok(html.includes('06/11/2026 14:03:27'), html);
    assert.ok(!html.includes('02:03:27'));
});

test('a user without a role shows the name alone (no «(false)»)', () => {
    assert.strictEqual(mod.submittedBy({ name: 'Rui', roles: [] }), 'Rui');
    assert.strictEqual(mod.submittedBy(null), 'Plataforma (automático)');
});

console.log(`statusHistoryModalPlatformRows: ${passed} ok`);
