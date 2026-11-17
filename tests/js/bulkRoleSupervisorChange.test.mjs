// LF-1394 — alteração em massa de cargo e supervisor (Registos Internos e
// Organograma). A metade do servidor é tests/Feature/BulkRoleSupervisorChangeTest
// e tests/Feature/OrganogramaBulkMoveTest.
//
// Run: `node tests/js/bulkRoleSupervisorChange.test.mjs`.
import test from 'node:test';
import assert from 'node:assert';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { loadModule } from './renderPage.mjs';

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };
globalThis.__lfPageProps = { errors: {}, auth: { user: { id: 1, roles: ['CEO'] } } };
const INERTIA_STUB = `
import { createElement } from 'react';
export const router = { post() {}, get() {}, patch() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: globalThis.__lfPageProps });
export const Link = ({ href, children }) => createElement('a', { href }, children);
export const Head = () => null;
`;

const staff = await loadModule('Components/Staff/StaffBulkChange.jsx', { inertiaStub: INERTIA_STUB });
const dialog = await loadModule('Components/Staff/BulkChangeDialog.jsx', { inertiaStub: INERTIA_STUB });
const team = await loadModule('Components/Staff/TeamDisplay.jsx', { inertiaStub: INERTIA_STUB });
const org = await loadModule('Pages/Organograma/Index.jsx', { inertiaStub: INERTIA_STUB });

test('LF-1362 em massa: com cargo novo, quem muda o supervisor tem de o confirmar', () => {
    const base = { ids: [1, 2], roleId: '7', canSupervisor: true };
    assert.strictEqual(staff.staffBulkReady({ ...base, supervisorMode: null }), false);
    assert.strictEqual(staff.staffBulkReady({ ...base, supervisorMode: staff.KEEP }), true);
    assert.strictEqual(staff.staffBulkReady({ ...base, supervisorMode: staff.CHANGE }), true);
    // Sem cargo, «manter» não muda nada: só «mudar» conta.
    assert.strictEqual(staff.staffBulkReady({ ...base, roleId: '', supervisorMode: staff.KEEP }), false);
    assert.strictEqual(staff.staffBulkReady({ ...base, roleId: '', supervisorMode: staff.CHANGE }), true);
    // Quem não muda o supervisor só precisa do cargo.
    assert.strictEqual(staff.staffBulkReady({ ids: [1], roleId: '7', canSupervisor: false }), true);
    assert.strictEqual(staff.staffBulkReady({ ids: [], roleId: '7', canSupervisor: false }), false);
});

test('o pedido: «manter» não manda o supervisor; «sem supervisor» manda null', () => {
    assert.deepStrictEqual(
        staff.staffBulkPayload({ ids: [1, 2], roleId: '7', supervisorMode: staff.KEEP, supervisorId: '9' }),
        { user_ids: [1, 2], role: 7 },
    );
    assert.deepStrictEqual(
        staff.staffBulkPayload({ ids: [1], roleId: '', supervisorMode: staff.CHANGE, supervisorId: '' }),
        { user_ids: [1], change_supervisor: true, supervisor: null },
    );
    assert.deepStrictEqual(
        staff.staffBulkPayload({ ids: [1], roleId: '3', supervisorMode: staff.CHANGE, supervisorId: '9' }),
        { user_ids: [1], role: 3, change_supervisor: true, supervisor: 9 },
    );
});

test('«Rever» pede dry_run; «Confirmar» não', () => {
    assert.deepStrictEqual(dialog.withDryRun({ user_ids: [1] }, true), { user_ids: [1], dry_run: true });
    assert.deepStrictEqual(dialog.withDryRun({ user_ids: [1] }, false), { user_ids: [1] });
});

test('um 422 com relatório mostra as linhas; um 422 de validação mostra a frase', () => {
    const rows = [{ id: 1, ok: false, error: 'x' }];
    assert.deepStrictEqual(
        dialog.describeError({ response: { status: 422, data: { message: 'Nada foi gravado.', rows } } }),
        { message: 'Nada foi gravado.', rows },
    );
    assert.deepStrictEqual(
        dialog.describeError({ response: { status: 422, data: { errors: { role: ['Não pode atribuir este cargo.'] } } } }),
        { message: 'Não pode atribuir este cargo.', rows: null },
    );
    assert.strictEqual(dialog.describeError({ response: { status: 403, data: {} } }).rows, null);
    assert.match(dialog.describeError(new Error('net')).message, /Nada foi gravado/);
});

test('o resumo conta quem muda, quem fica igual e quem é recusado', () => {
    assert.deepStrictEqual(
        dialog.summarizeRows([
            { ok: true, changes: ['Cargo: a → b'] },
            { ok: true, changes: [] },
            { ok: false, changes: [] },
        ]),
        { changing: 1, unchanged: 1, failed: 1 },
    );
});

test('o relatório mostra a recusa e o que muda em cada pessoa', () => {
    const html = renderToStaticMarkup(React.createElement(dialog.ReportRows, {
        rows: [
            { id: 1, name: 'Ana', ok: true, changes: ['Cargo: Consultor(a) → Diretor(a) de Equipa'], warnings: [] },
            { id: 2, name: null, ok: false, error: 'Pessoa não encontrada ou fora do seu alcance.', changes: [], warnings: [] },
        ],
    }));
    assert.ok(html.includes('Ana'));
    assert.ok(html.includes('Diretor(a) de Equipa'));
    assert.ok(html.includes('Recusado'));
    assert.ok(html.includes('#2'));
});

test('Registos Internos: com seleção cada pessoa tem caixa; sem ela, não', () => {
    const people = [{ id: 5, name: 'Rui' }];
    const off = renderToStaticMarkup(React.createElement(team.default, { title: 'T', people, currentUser: null }));
    assert.ok(!off.includes('type="checkbox"'));
    const on = renderToStaticMarkup(React.createElement(team.default, {
        title: 'T', people, currentUser: null,
        selection: { isSelected: (id) => id === 5, toggle() {} },
    }));
    assert.ok(on.includes('type="checkbox"'));
    assert.ok(on.includes('checked'));
    assert.ok(on.includes('Selecionar Rui'));
});

test('Organograma: o supervisor novo nunca é um selecionado nem alguém abaixo dele', () => {
    const names = { 1: 'CEO', 2: 'DE A', 3: 'Cons A', 4: 'DE B', 9: 'Órfão' };
    const subtree = { 1: new Set([1, 2, 3, 4]), 2: new Set([2, 3]), 3: new Set([3]), 4: new Set([4]) };
    const ids = org.bulkTargets(names, subtree, [2]).map((t) => t.id);
    assert.ok(!ids.includes(2));
    assert.ok(!ids.includes(3));
    assert.ok(ids.includes(1));
    assert.ok(ids.includes(4));
    assert.ok(ids.includes(9));
});

test('Organograma: a caixa de seleção só existe no modo de seleção', () => {
    assert.strictEqual(org.SelectBox({ id: 1, name: 'Ana', selection: null }), null);
    const calls = [];
    const el = org.SelectBox({ id: 1, name: 'Ana', selection: { isSelected: () => false, toggle: (id, n) => calls.push([id, n]) } });
    el.props.onChange();
    assert.deepStrictEqual(calls, [[1, 'Ana']]);
    let stopped = false;
    el.props.onClick({ stopPropagation: () => { stopped = true; } });
    assert.ok(stopped, 'o clique na caixa não abre/fecha o ramo');
});
