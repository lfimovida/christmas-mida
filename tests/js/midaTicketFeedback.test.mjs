import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { bundleDir } from './bundleDir.mjs';
import { act, render } from './reactHarness.mjs';

async function load() {
    const root = fileURLToPath(new URL('../..', import.meta.url));
    const outfile = join(bundleDir('mida-ticket-feedback-'), 'bundle.mjs');
    const stubs = new Map([
        ['@inertiajs/react', `import React from 'react'; export const Head = () => null; export const Link = ({children, ...p}) => <a {...p}>{children}</a>; export const router = { reload: (p) => globalThis.__ticketReloads.push(p), post: (url, data, options) => globalThis.__ticketFeedback.push({url, data, options}) }; export function useForm(data) { return { data, errors: {}, processing: false, transform() {}, post(url, options) { globalThis.__ticketFeedback.push({url, data, options}); } }; }`],
        ['@/Layouts/AuthenticatedLayout', `export default ({children}) => <main>{children}</main>;`],
        ['@/Components/InputError', `export default ({message}) => message ? <p>{message}</p> : null;`],
        ['@/Components/PrimaryButton', `export default (p) => <button {...p}>{p.children}</button>;`],
        ['@/Components/Tickets/TicketStatusBadge', `export default () => null;`],
        ['@/Components/Tickets/MidaTicketSuggestion', `export default () => null;`],
        ['@/Components/toast', `export const toastFlash = () => {};`],
        ['@/lib/tickets', `export const formatTicketDate = () => ''; export const formatTicketFileSize = () => '';`],
    ]);
    await build({ entryPoints: [join(root, 'resources/js/Pages/Tickets/Show.jsx')], outfile, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', external: ['react', 'react-dom/server', 'react/jsx-runtime'], logLevel: 'silent', plugins: [{ name: 'ticket-show-stubs', setup(b) {
        b.onResolve({ filter: /.*/ }, ({ path }) => stubs.has(path) ? { path, namespace: 'stub' } : undefined);
        b.onLoad({ filter: /.*/, namespace: 'stub' }, ({ path }) => ({ contents: stubs.get(path), loader: 'jsx' }));
    } }] });
    return (await import(pathToFileURL(outfile).href)).default;
}

const props = { auth: { user: { id: 1 } }, ticket: { id: 15, status: 'aberto', reference: 'TK-15', is_own: true }, comments: [{ id: 2, is_mida: true, body: 'Clique em Guardar.', can_feedback: true }] };
function nodes(tree, type) {
    return (tree.children || []).flatMap(child => [...(child.type === type ? [child] : []), ...nodes(child, type)]);
}

test('author gets two feedback choices; history remains after human handoff', async () => {
    const Show = await load();
    globalThis.route = (name, id) => `/tickets/${id}/${name}`;
    const html = renderToStaticMarkup(React.createElement(Show, props));
    assert.match(html, /Resolveu/);
    assert.match(html, /Não resolveu/);
    const done = renderToStaticMarkup(React.createElement(Show, { ...props, comments: [{ ...props.comments[0], can_feedback: false, feedback: 'unresolved' }] }));
    assert.match(done, /Clique em Guardar/);
    assert.match(done, /equipa de suporte vai continuar/);
    assert.doesNotMatch(done, />Resolveu<|>Não resolveu</);
});

test('same-tick feedback clicks submit only once with the original comment id', async () => {
    const Show = await load();
    globalThis.__ticketFeedback = [];
    const tree = render(React.createElement(Show, props));
    const choices = nodes(tree, 'button').filter(n => n.props.type === 'button');
    act(() => { choices[1].props.onClick(); choices[0].props.onClick(); });
    assert.equal(globalThis.__ticketFeedback.length, 1);
    assert.deepEqual(globalThis.__ticketFeedback[0].data, { comment_id: 2, feedback: 'unresolved' });
});

// LF-100457 (browser validation of #789): with @inertiajs/react 1.2.0 a useForm
// transform() set just before post() is dropped (submit is a useCallback holding an
// earlier render's transform), so the server got `{}`. The stub's useForm reproduces
// that: post() sends only the form data. The page must post the payload explicitly.
test('each feedback button posts its comment id and choice to the feedback route', async () => {
    const Show = await load();
    globalThis.route = (name, id) => `/tickets/${id}/${name}`;
    for (const [index, value] of [[0, 'resolved'], [1, 'unresolved']]) {
        globalThis.__ticketFeedback = [];
        const tree = render(React.createElement(Show, props));
        const choices = nodes(tree, 'button').filter(n => n.props.type === 'button');
        act(() => { choices[index].props.onClick(); });
        assert.equal(globalThis.__ticketFeedback.length, 1);
        assert.equal(globalThis.__ticketFeedback[0].url, '/tickets/15/tickets.mida-feedback');
        assert.deepEqual(globalThis.__ticketFeedback[0].data, { comment_id: 2, feedback: value });
        assert.equal(globalThis.__ticketFeedback[0].options.preserveScroll, true);
    }
});

test('polls queued analysis only and leaves reply editor out of partial reload', async () => {
    const Show = await load();
    const set = globalThis.setInterval;
    const clear = globalThis.clearInterval;
    const timers = [];
    globalThis.__ticketReloads = [];
    globalThis.setInterval = (fn, delay) => { timers.push({ fn, delay }); return 1; };
    globalThis.clearInterval = () => {};
    try {
        render(React.createElement(Show, { ...props, midaPending: false }));
        assert.equal(timers.length, 0);
        render(React.createElement(Show, { ...props, midaPending: true }));
        assert.equal(timers.length, 1);
        assert.equal(timers[0].delay, 5000);
        timers[0].fn();
        assert.deepEqual(globalThis.__ticketReloads[0].only, ['ticket', 'comments', 'midaAutomation', 'midaPending']);
    } finally {
        globalThis.setInterval = set;
        globalThis.clearInterval = clear;
    }
});

test('renders Markdown in automatic and human replies without changing identity or sources', async () => {
    const Show = await load();
    const automatic = { ...props.comments[0], body: 'Abra **Processos de Crédito** e consulte *a etapa*.', sources: [{ title: 'Processos de Crédito', url: '/manual/processos-de-credito' }] };
    const human = { id: 3, is_mida: false, author_name: 'Duarte', body: 'Confirme **os documentos**.' };
    const html = renderToStaticMarkup(React.createElement(Show, { ...props, comments: [automatic, human] }));
    assert.match(html, /<strong>Processos de Crédito<\/strong>/);
    assert.match(html, /<em>a etapa<\/em>/);
    assert.match(html, /<strong>os documentos<\/strong>/);
    assert.doesNotMatch(html, /\*\*Processos de Crédito\*\*/);
    assert.match(html, />MIDA<\/span>/);
    assert.match(html, />Duarte<\/span>/);
    assert.equal((html.match(/Assistência automática MIDA/g) || []).length, 1);
    assert.match(html, /Fontes consultadas:/);
    assert.match(html, /href="\/manual\/processos-de-credito"/);
    assert.equal(automatic.body, 'Abra **Processos de Crédito** e consulte *a etapa*.');
});

test('preserves paragraphs, line breaks, lists and legacy plain messages', async () => {
    const Show = await load();
    const body = 'Primeira linha\nSegunda linha\n\nOutro parágrafo  \nQuebra explícita\n\n- Um\n- Dois\n\n1. Primeiro\n2. Segundo';
    const html = renderToStaticMarkup(React.createElement(Show, { ...props, comments: [{ ...props.comments[0], body }] }));
    assert.match(html, /whitespace-pre-wrap[^>]*>Primeira linha\nSegunda linha<\/p>/);
    assert.match(html, /Outro parágrafo<br\s*\/?>\nQuebra explícita/);
    assert.match(html, /<ul class="list-disc[^>]*>\n<li>Um<\/li>\n<li>Dois<\/li>/);
    assert.match(html, /<ol class="list-decimal[^>]*>\n<li>Primeiro<\/li>/);
    const plain = 'Mensagem antiga, sem formatação.\nLinha seguinte.';
    const legacy = renderToStaticMarkup(React.createElement(Show, { ...props, comments: [{ id: 3, is_mida: false, author_name: 'Duarte', body: plain }] }));
    assert.ok(legacy.includes(plain));
});

test('allows safe links and renders code as text while blocking active HTML and unsafe URLs', async () => {
    const Show = await load();
    const body = '[manual](/manual/documentos) [site](https://example.test/help) [section](#resposta) [js](javascript:alert%281%29) [data](data:text/html,evil) [vb](vbscript:evil) [protocol](//evil.test)\n\n![tracking](https://evil.test/pixel)\n\n<script>alert(1)</script>\n<iframe src="https://evil.test"></iframe>\n<img src=x onerror=alert(1)>\n<svg onload=alert(1)></svg>\n\n```js\nalert("literal");\n```';
    const html = renderToStaticMarkup(React.createElement(Show, { ...props, comments: [{ ...props.comments[0], body }] }));
    assert.match(html, /href="\/manual\/documentos"/);
    // LF-100882: a MIDA comment keeps only platform and official links; an outside link is text.
    assert.doesNotMatch(html, /href="https:\/\/example\.test/);
    assert.match(html, /<span>site<\/span>/);
    assert.match(html, /href="#resposta"/);
    assert.doesNotMatch(html, /<(?:script|iframe|img|svg)\b|href="(?:javascript:|data:|vbscript:|\/\/)|\son(?:error|load)=/i);
    assert.match(html, /<code class="language-js">alert\(&quot;literal&quot;\);/);
});

// LF-100457 (review of 1b1101bb5): the «não vem do manual» marker is a badge driven by the
// comment's manual_coverage; the model text is rendered as is and never scanned.
test('shows the not-from-the-manual badge from manual_coverage only', async () => {
    const Show = await load();
    const body = 'Use uma password longa.';
    const html = (coverage) => renderToStaticMarkup(React.createElement(Show, { ...props, comments: [{ ...props.comments[0], body, manual_coverage: coverage }] }));
    assert.match(html('partial'), /Parte desta resposta não vem do manual/);
    assert.match(html('none'), /Esta resposta não vem do manual/);
    assert.doesNotMatch(html('full'), /não vem do manual/);
    assert.doesNotMatch(html(null), /não vem do manual/);
    const marked = renderToStaticMarkup(React.createElement(Show, { ...props, comments: [{ ...props.comments[0], body: 'Isto não vem do manual.', manual_coverage: 'full' }] }));
    assert.equal((marked.match(/não vem do manual/g) || []).length, 1);
});

// LF-100882 (t3z on #1221): a planted link in a MIDA comment is text; a person's comment keeps its links.
test('a MIDA comment keeps only allowed links; a person keeps outside links', async () => {
    const Show = await load();
    const planted = '[Ver documento](https://attacker.invalid/?d=1) [o banco](mailto:fora@attacker.invalid) [Decreto](https://data.dre.pt/eli/lei/83/2017/08/18/p/dre/pt/pdf) [manual](/manual/documentos)';
    const html = renderToStaticMarkup(React.createElement(Show, { ...props, comments: [{ ...props.comments[0], body: planted }] }));
    assert.doesNotMatch(html, /href="(?:https:\/\/attacker|mailto:)/);
    assert.match(html, /<span>Ver documento<\/span>/);
    assert.match(html, /href="https:\/\/data\.dre\.pt\/eli\/lei\/83\/2017\/08\/18\/p\/dre\/pt\/pdf"[^>]*target="_blank"/);
    assert.match(html, /href="\/manual\/documentos"/);
    const human = renderToStaticMarkup(React.createElement(Show, { ...props, comments: [{ id: 3, is_mida: false, author_name: 'Duarte', body: '[site](https://example.test/help)' }] }));
    assert.match(human, /href="https:\/\/example\.test\/help"[^>]*target="_blank"[^>]*rel="noopener noreferrer"/);
});
