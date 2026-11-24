import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { bundleDir } from './bundleDir.mjs';

// Página do ticket (docs/superpowers/specs/2026-11-24-tickets-pagina-design.md):
// a vista simples para quem não gere e a vista completa, sem «Análise complementar
// MIDA», para quem gere. Só o que a página mostra e os PATCH que envia.
export async function load() {
    const root = fileURLToPath(new URL('../..', import.meta.url));
    const outfile = join(bundleDir('ticket-page-views-'), 'bundle.mjs');
    const stubs = new Map([
        ['@inertiajs/react', `import React from 'react'; export const Head = () => null; export const Link = ({children, ...p}) => <a {...p}>{children}</a>; export const router = { reload() {}, post() {}, patch: (url, data, options) => globalThis.__ticketPatches.push({url, data, options}) }; export function useForm(data) { return { data, errors: {}, processing: false, isDirty: false, transform() {}, setData() {}, reset() {}, post() {}, patch() {} }; }`],
        ['@/Layouts/AuthenticatedLayout', `export default ({children}) => <main>{children}</main>;`],
        ['@/Components/InputError', `export default ({message}) => message ? <p>{message}</p> : null;`],
        ['@/Components/PrimaryButton', `export default (p) => <button {...p}>{p.children}</button>;`],
        ['@/Components/Tickets/TicketStatusBadge', `export default () => null;`],
        ['@/Components/toast', `export const toastFlash = () => {};`],
        ['@/lib/tickets', `export const formatTicketDate = () => ''; export const formatTicketFileSize = () => '';`],
    ]);
    await build({ entryPoints: [join(root, 'resources/js/Pages/Tickets/Show.jsx')], outfile, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', external: ['react', 'react-dom/server', 'react/jsx-runtime'], logLevel: 'silent', alias: { '@': join(root, 'resources/js') }, plugins: [{ name: 'ticket-show-stubs', setup(b) {
        b.onResolve({ filter: /.*/ }, ({ path }) => stubs.has(path) ? { path, namespace: 'stub' } : undefined);
        b.onLoad({ filter: /.*/, namespace: 'stub' }, ({ path }) => ({ contents: stubs.get(path), loader: 'jsx' }));
    } }] });
    return (await import(pathToFileURL(outfile).href)).default;
}

export const baseProps = {
    auth: { user: { id: 7 } },
    ticket: { id: 143, status: 'aberto', reference: 'TK-143', title: 'Comissões', description: 'Onde vejo as minhas comissões?', is_own: false, is_closed: false, assigned_to: null, author_name: 'Designer Consultor' },
    comments: [{ id: 2, is_mida: true, body: 'Abra o cartão Comissões.', can_feedback: false }],
    statuses: { aberto: 'Aberto', em_analise: 'Em análise', resolvido: 'Resolvido', fechado: 'Fechado' },
    managers: [{ id: 7, name: 'Dev' }],
};

globalThis.route = (name, id) => `/${name}/${id}`;
globalThis.__ticketPatches = [];

export const html = (Show, props) => renderToStaticMarkup(React.createElement(Show, { ...baseProps, ...props }));

test('no análise complementar for managers nor authors', async () => {
    const Show = await load();
    const draft = { midaDraftsEnabled: true, midaSuggestion: { status: 'suggested', body: 'Rascunho x', sources: [] } };
    for (const canManage of [true, false]) {
        const out = html(Show, { canManage, ...draft });
        assert.doesNotMatch(out, /Análise complementar/, `canManage=${canManage}`);
        assert.doesNotMatch(out, /Preparar sugestão|Pedir nova análise/, `canManage=${canManage}`);
    }
});
