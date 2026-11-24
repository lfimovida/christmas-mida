import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { bundleDir } from './bundleDir.mjs';
import { act, render } from './reactHarness.mjs';

// Página do ticket (decisão de Francisco, 24/11/2026):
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

// ── Task 2: cartão «Resposta» (só gestores) ────────────────────────────────────
const manager = (extra = {}) => ({ canManage: true, ...extra });
const answered = { midaAutomation: { state: 'answered', explanation: 'A MIDA publicou uma resposta automática.' } };
const escalated = { midaAutomation: { state: 'escalated', reason: 'missing_information', explanation: 'Não há informação suficiente no manual autorizado.' } };
const withFeedback = (feedback) => ({ comments: [{ ...baseProps.comments[0], feedback }] });
function nodes(tree, type) {
    return (tree.children || []).flatMap(child => [...(child.type === type ? [child] : []), ...nodes(child, type)]);
}
const button = (tree, label) => nodes(tree, 'button').find(n => [].concat(n.props.children).join('') === label);

test("answered with the author's «Resolvido»: Resposta card, verdict and Fechar ticket", async () => {
    const Show = await load();
    const out = html(Show, manager({ ...answered, ...withFeedback('resolved') }));
    assert.match(out, /aria-label="Resposta"/);
    assert.match(out, /Respondido pela MIDA/);
    assert.match(out, /Autor: Resolvido/);
    assert.match(out, />Fechar ticket</);
    assert.doesNotMatch(out, /Atribuir a mim/);
});

test("answered without the author's choice yet still offers Fechar ticket", async () => {
    const Show = await load();
    const out = html(Show, manager(answered));
    assert.match(out, /O autor ainda não respondeu/);
    assert.match(out, />Fechar ticket</);
});

test('a closed ticket has no Fechar ticket', async () => {
    const Show = await load();
    const out = html(Show, manager({ ...answered, ticket: { ...baseProps.ticket, status: 'fechado', is_closed: true } }));
    assert.match(out, /Respondido pela MIDA/);
    assert.doesNotMatch(out, /Fechar ticket/);
});

test('escalated and unassigned: needs the team, the reason and Atribuir a mim', async () => {
    const Show = await load();
    const out = html(Show, manager(escalated));
    assert.match(out, /Precisa de resposta da equipa/);
    assert.match(out, /Não há informação suficiente no manual autorizado\./);
    assert.match(out, />Atribuir a mim</);
    assert.doesNotMatch(out, /Fechar ticket/);
});

test('Atribuir a mim hides when already mine or when I am not a manager on the list', async () => {
    const Show = await load();
    assert.doesNotMatch(html(Show, manager({ ...escalated, ticket: { ...baseProps.ticket, assigned_to: 7 } })), /Atribuir a mim/);
    assert.doesNotMatch(html(Show, manager({ ...escalated, managers: [] })), /Atribuir a mim/);
});

test('queued: says MIDA is analysing, no buttons', async () => {
    const Show = await load();
    const out = html(Show, manager({ midaAutomation: { state: 'queued' } }));
    assert.match(out, /A MIDA está a analisar/);
    assert.doesNotMatch(out, /Fechar ticket|Atribuir a mim/);
});

test('Fechar ticket patches status fechado once, even on a same-tick double click', async () => {
    const Show = await load();
    globalThis.__ticketPatches = [];
    const tree = render(React.createElement(Show, { ...baseProps, ...manager(answered) }));
    const close = button(tree, 'Fechar ticket');
    act(() => { close.props.onClick(); close.props.onClick(); });
    assert.equal(globalThis.__ticketPatches.length, 1);
    assert.match(globalThis.__ticketPatches[0].url, /admin\.tickets\.update\/143/);
    assert.deepEqual(globalThis.__ticketPatches[0].data, { status: 'fechado' });
    tree.unmount();
});

test('Atribuir a mim patches the current status and my id', async () => {
    const Show = await load();
    globalThis.__ticketPatches = [];
    const tree = render(React.createElement(Show, { ...baseProps, ...manager(escalated) }));
    act(() => { button(tree, 'Atribuir a mim').props.onClick(); });
    assert.deepEqual(globalThis.__ticketPatches[0].data, { status: 'aberto', assigned_to: 7 });
    tree.unmount();
});

test('a non-manager sees no Resposta, Gerir nor Contexto', async () => {
    const Show = await load();
    const out = html(Show, { canManage: false, ...answered, ...withFeedback('resolved') });
    assert.doesNotMatch(out, /aria-label="Resposta"|Respondido pela MIDA/);
    assert.doesNotMatch(out, /aria-label="Gerir ticket"|aria-label="Contexto"/);
});

// ── Task 3: o veredicto do autor na resposta da MIDA e as cores LF ────────────
const midaItem = (out) => out.match(/<li[^>]*>(?:(?!<\/li>).)*Assistência automática MIDA(?:(?!<\/li>).)*<\/li>/s)?.[0] ?? '';

test("a manager sees «Autor: Não resolvido» on the MIDA reply; the author does not", async () => {
    const Show = await load();
    const fb = withFeedback('unresolved');
    assert.match(midaItem(html(Show, manager(fb))), /Autor: Não resolvido/);
    const authorView = html(Show, { canManage: false, ...fb });
    assert.doesNotMatch(authorView, /Autor:/);
    assert.match(authorView, /equipa de suporte vai continuar/);
});

test('the MIDA reply uses LF tokens, not the old blue/amber classes', async () => {
    const Show = await load();
    const item = midaItem(html(Show, manager()));
    assert.match(item, /bg-surface-accent-subtle/);
    assert.doesNotMatch(item, /bg-blue-100|text-blue-800|bg-amber-50/);
});

// Final review: an escalated ticket someone already closed offers no «Atribuir a mim».
test('a closed escalated ticket has no Atribuir a mim', async () => {
    const Show = await load();
    const out = html(Show, manager({ ...escalated, ticket: { ...baseProps.ticket, status: 'fechado', is_closed: true } }));
    assert.match(out, /Precisa de resposta da equipa/);
    assert.doesNotMatch(out, /Atribuir a mim/);
});

// a2 on #1694: fg-accent on accent-muted is 4.35:1; the badge text must be fg-primary.
test('the MIDA badge text has enough contrast (fg-primary on accent-muted)', async () => {
    const Show = await load();
    const badge = html(Show, manager()).match(/<span[^>]*>Assistência automática MIDA<\/span>/)?.[0] ?? '';
    assert.match(badge, /bg-surface-accent-muted/);
    assert.match(badge, /text-fg-primary/);
    assert.doesNotMatch(badge, /text-fg-accent/);
});
