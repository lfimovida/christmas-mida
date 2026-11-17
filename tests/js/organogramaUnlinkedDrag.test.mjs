// LF-1505 — a lista «Sem supervisor atribuído» do organograma arrasta-se para
// um nó da árvore. Um item sem supervisor só é arrastável a quem pode editar
// (`canEdit` -> `dnd`), e ao largar chama a MESMA callback dos nós.
//
// Run: `node tests/js/organogramaUnlinkedDrag.test.mjs`.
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

const { UnlinkedUser } = await loadModule('Pages/Organograma/Index.jsx', { inertiaStub: INERTIA_STUB });
const user = { id: 7, name: 'Ana Sem Chefe', role: 'Consultant' };

test('papel que edita: o item é arrastável', () => {
    const html = renderToStaticMarkup(
        React.createElement(UnlinkedUser, { user, dnd: { canEdit: true, dragId: null } }),
    );
    assert.ok(html.includes('draggable="true"'));
    assert.ok(html.includes('Ana Sem Chefe'));
});

test('papel sem edição (sem dnd): continua só texto', () => {
    const html = renderToStaticMarkup(React.createElement(UnlinkedUser, { user, dnd: null }));
    assert.ok(!html.includes('draggable'));
    assert.ok(html.includes('Ana Sem Chefe'));
});

test('o arrasto regista o id no estado partilhado dos nós', () => {
    const calls = [];
    const dnd = { canEdit: true, dragId: null, onDragStart: (id) => calls.push(id), onDragEnd() {} };
    const el = UnlinkedUser({ user, dnd });
    el.props.onDragStart({ dataTransfer: { setData() {} } });
    assert.deepStrictEqual(calls, [7]);
});
