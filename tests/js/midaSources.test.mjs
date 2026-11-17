import test from 'node:test';
import assert from 'node:assert/strict';
import { loadPage, renderPage, plain } from './renderPage.mjs';

globalThis.window = { Laravel: {}, location: { origin: 'http://localhost' } };
globalThis.document = { querySelector: () => null };
globalThis.__lfPageProps = { auth: { user: { roles: ['SuperAdmin'], name: 'Admin' } }, flash: {}, errors: {}, restrictedToVisualAssets: true };
const inertiaStub = `
import { createElement } from 'react';
export const router = { delete() {}, post() {}, get() {}, visit() {} };
export const usePage = () => ({ props: globalThis.__lfPageProps });
export const Link = ({ href, children }) => createElement('a', { href }, children);
export const Head = () => null;
export const useForm = (data) => ({ data, setData() {}, post() {}, put() {}, reset() {}, processing: false, errors: globalThis.__lfFormErrors || {} });
`;
const Index = await loadPage('Admin/Mida/Sources/Index.jsx', { inertiaStub });
const Show = await loadPage('Admin/Mida/Sources/Show.jsx', { inertiaStub });
globalThis.route = (name, params) => '/__route__/' + name + '/' + (Array.isArray(params) ? params.join('/') : params || '');
const auth = globalThis.__lfPageProps.auth;
const source = { id: 20, key: 'source-uuid', name: 'Regulamentos', type: 'internal_document', status: 'success', enabled: true };

test('listagem usa a chave de binding da fonte e mostra ambos os grupos', () => {
    const html = renderPage(Index, { auth, sources: [source, { ...source, id: 1, key: 'dre', name: 'DRE', type: 'dre' }], midaEnabled: true });
    assert.ok(html.includes('/__route__/admin.mida.sources.show/source-uuid'));
    assert.ok(plain(html).includes('Fontes oficiais'));
    assert.ok(plain(html).includes('Fontes internas da L&F'));
});

test('fonte disabled e MIDA global disabled bloqueiam upload e explicam audiência', () => {
    for (const props of [{ source: { ...source, enabled: false }, midaEnabled: true }, { source, midaEnabled: false }]) {
        const html = renderPage(Show, { auth, documents: [], ...props });
        assert.match(html, /<button[^>]*disabled[^>]*>[^<]*(?:Carregar PDF|Ative a fonte)/);
        assert.ok(plain(html).includes('partilhado com os utilizadores da MIDA'));
        assert.ok(plain(html).includes('15 MB'));
    }
});

test('erros dos formulários são visíveis e fonte oficial não permite renomear', () => {
    globalThis.__lfFormErrors = { document: 'PDF inválido', name: 'Nome obrigatório' };
    assert.ok(plain(renderPage(Show, { auth, source, midaEnabled: true })).includes('PDF inválido'));
    assert.ok(plain(renderPage(Index, { auth, sources: [], midaEnabled: true })).includes('Nome obrigatório'));
    const official = renderPage(Show, { auth, source: { ...source, type: 'dre', key: 'dre' }, midaEnabled: true });
    assert.ok(!official.includes('id="name"'));
    assert.ok(!official.includes('type="file"'));
    globalThis.__lfFormErrors = {};
});
