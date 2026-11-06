import test from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { renderToStaticMarkup } from 'react-dom/server';
import React from 'react';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { bundleDir } from './bundleDir.mjs';
import { act, render } from './reactHarness.mjs';

const root = fileURLToPath(new URL('../..', import.meta.url));
const calls = [];
let finish = null;

async function load() {
    const outfile = join(bundleDir('mida-ticket-suggestion-'), 'bundle.mjs');
    const stubs = new Map([
        // useForm as @inertiajs/react 1.2.0 builds it (LF-100581): \`transform\` is a
        // per-render variable and submit is a useCallback over [data], so a
        // transform() set in a later render is not the one submit reads.
        ['@inertiajs/react', `import React from 'react'; export function useForm(initial) { const [data] = React.useState(initial); const [processing, setProcessing] = React.useState(false); let transform = (d) => d; const submit = React.useCallback((url, options) => { globalThis.__midaCalls.push({ url, data: transform(data), options }); setProcessing(true); globalThis.__midaFinish = () => { setProcessing(false); options.onFinish?.(); }; }, [data]); return { data, processing, errors: {}, transform(fn) { transform = fn; }, post: submit }; } export const router = { post(url, data, options) { globalThis.__midaCalls.push({ url, data, options }); globalThis.__midaFinish = (errors) => { if (errors) options.onError?.(errors); else options.onSuccess?.({ props: {} }); options.onFinish?.(); }; } };`],
        ['@/Components/InputError', `export default ({message}) => message ? <p>{message}</p> : null;`],
        ['@/Components/PrimaryButton', `export default (props) => <button {...props}>{props.children}</button>;`],
        ['@/Components/toast', `export const toastFlash = () => {};`],
    ]);
    const plugin = { name: 'mida-ticket-stubs', setup(b) {
        b.onResolve({ filter: /.*/ }, ({ path }) => stubs.has(path) ? ({ path, namespace: 'mida-ticket-stub' }) : undefined);
        b.onLoad({ filter: /.*/, namespace: 'mida-ticket-stub' }, ({ path }) => ({ contents: stubs.get(path), loader: 'jsx' }));
    } };
    await build({ entryPoints: [join(root, 'resources/js/Components/Tickets/MidaTicketSuggestion.jsx')], outfile, bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', external: ['react', 'react-dom/server', 'react/jsx-runtime'], logLevel: 'silent', plugins: [plugin] });
    return (await import(pathToFileURL(outfile).href)).default;
}

const ticket = { id: 15, status: 'aberto', is_closed: false };
const suggestion = {
    status: 'suggested', created_at: '2026-10-15T12:00:00Z', generation_id: '11111111-1111-4111-8111-111111111111',
    body: 'Pode **guardar** o rascunho e continuar mais tarde.\n\n- Continuar depois\n- Rever os dados\n\n[Manual](/manual/emitir-financiamento)',
    evidence_quote: 'O manual permite guardar um rascunho.',
    sources: [{ id: 1, title: 'Emitir Financiamento', url: '/manual/emitir-financiamento' }],
};

test('renders concise Markdown answer, separate source and collapsed safe excerpt', async () => {
    const Component = await load();
    const html = renderToStaticMarkup(React.createElement(Component, { ticket, suggestion }));
    assert.match(html, /Pode <strong>guardar<\/strong> o rascunho/);
    assert.match(html, /<strong>guardar<\/strong>/);
    assert.match(html, /class="list-disc/);
    assert.match(html, /Emitir Financiamento/);
    assert.match(html, /<details(?:\s|>)/);
    assert.match(html, /O manual permite guardar/);
    assert.doesNotMatch(html, /<img|<script|javascript:|onerror/);
});

test('filters unsafe and non-authorized links, including malicious source URLs', async () => {
    const Component = await load();
    const malicious = { ...suggestion, body: '[safe](/manual/emitir-financiamento) [nested](/manual/a/b) [internal](/admin) [evil](https://evil.test) [proto](//evil.test) [js](javascript:alert(1)) ![x](/manual/x.png) <script>alert(1)</script><iframe src="//evil.test" onload="alert(1)"></iframe><img src="x" onerror="alert(1)">', sources: [{ id: 2, title: 'Valid', url: '/manual/emitir-financiamento' }, { id: 3, title: 'Evil', url: 'javascript:alert(1)' }] };
    const html = renderToStaticMarkup(React.createElement(Component, { ticket, suggestion: malicious }));
    assert.match(html, /href="\/manual\/emitir-financiamento"/);
    assert.doesNotMatch(html, /href="javascript:/);
    assert.doesNotMatch(html, /href="https:\/\/evil/);
    assert.doesNotMatch(html, /<img/);
});

test('coalesces same-tick clicks and sends a fresh token for deliberate reanalysis', async () => {
    const Component = await load();
    globalThis.route = (name, id) => `/tickets/${id}/${name}`;
    calls.length = 0; finish = null; globalThis.__midaCalls = calls;
    const tree = render(React.createElement(Component, { ticket, suggestion: null }));
    const button = tree.children.flatMap((node) => node.children || []).find((node) => node.type === 'form')?.children.find((node) => node.type === 'button');
    assert.ok(button);
    act(() => { button.props.onClick?.({ preventDefault() {} }); });
    act(() => { button.props.onClick?.({ preventDefault() {} }); });
    assert.equal(calls.length, 0, 'button click is handled by form submit');
    const form = tree.children.find((node) => node.type === 'section').children.find((node) => node.type === 'form');
    act(() => { form.props.onSubmit({ preventDefault() {} }); form.props.onSubmit({ preventDefault() {} }); });
    assert.equal(calls.length, 1);
    assert.deepEqual(calls[0].data, { expected_generation: null });
    act(() => globalThis.__midaFinish?.());
    const second = render(React.createElement(Component, { ticket, suggestion }));
    const secondForm = second.children.find((node) => node.type === 'section').children.find((node) => node.type === 'form');
    act(() => secondForm.props.onSubmit({ preventDefault() {} }));
    assert.deepEqual(calls.at(-1).data, { expected_generation: suggestion.generation_id });
});

// LF-100457 round 7: the draft's origin label comes from manual_coverage / its sources.
test('labels a draft by where it comes from', async () => {
    const Component = await load();
    const html = (extra) => renderToStaticMarkup(React.createElement(Component, { ticket, suggestion: { ...suggestion, ...extra } }));
    assert.match(html({}), /Orientação encontrada no manual/);
    assert.match(html({ manual_coverage: 'full' }), /Orientação encontrada no manual/);
    assert.match(html({ manual_coverage: 'partial' }), /Orientação em parte encontrada no manual/);
    for (const extra of [{ manual_coverage: 'none', sources: [] }, { manual_coverage: 'none' }, { sources: [] }]) {
        const out = html(extra);
        assert.match(out, /Orientação de conhecimento geral \(não vem do manual\)/);
        assert.doesNotMatch(out, /Orientação encontrada no manual/);
    }
    assert.match(html({ status: 'escalate' }), /Intervenção humana necessária/);
});

const text = (node) => node.text ?? (node.children ?? []).map(text).join('');

// LF-100581: «Pedir nova análise» on the same page, after the first analysis
// arrived, must send the generation now on screen. With useForm.transform()
// + post() (Inertia 1.2.0) it sent the one of the first click (null), and the
// server kept the old draft.
test('a reanalysis on the same page posts the generation now shown, with local processing and errors', async () => {
    const Component = await load();
    globalThis.route = (name, id) => `/tickets/${id}/${name}`;
    calls.length = 0; globalThis.__midaCalls = calls;
    let show = null;
    function Host() {
        const [current, setCurrent] = React.useState(null);
        show = setCurrent;
        return React.createElement(Component, { ticket, suggestion: current });
    }
    const tree = render(React.createElement(Host));
    const form = () => tree.children.find((node) => node.type === 'section').children.find((node) => node.type === 'form');
    const button = () => form().children.find((node) => node.type === 'button');

    act(() => form().props.onSubmit({ preventDefault() {} }));
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, '/tickets/15/admin.tickets.suggest');
    assert.deepEqual(calls[0].data, { expected_generation: null });
    assert.equal(calls[0].options.preserveScroll, true);
    assert.equal(button().props.disabled, true, 'the button is disabled while the request runs');
    act(() => globalThis.__midaFinish());
    assert.equal(button().props.disabled, false);

    act(() => show(suggestion));
    act(() => form().props.onSubmit({ preventDefault() {} }));
    assert.equal(calls.length, 2);
    assert.deepEqual(calls[1].data, { expected_generation: suggestion.generation_id });
    act(() => globalThis.__midaFinish({ suggestion: 'Já existe uma análise deste ticket em curso.' }));
    assert.ok(text(form()).includes('Já existe uma análise deste ticket em curso.'), 'the error is shown');

    const newer = { ...suggestion, generation_id: '22222222-2222-4222-8222-222222222222' };
    act(() => show(newer));
    act(() => form().props.onSubmit({ preventDefault() {} }));
    assert.deepEqual(calls[2].data, { expected_generation: newer.generation_id });
    assert.ok(!text(form()).includes('Já existe uma análise'), 'a new request clears the old error');
    act(() => globalThis.__midaFinish());
});
