import assert from "node:assert/strict";
import test from "node:test";
import fs from "node:fs";
import React from "react";
import { render, act, find } from "./reactHarness.mjs";
import { loadModule, loadPageModule } from "./renderPage.mjs";
import { build } from "esbuild";
import { bundleDir } from "./bundleDir.mjs";
import { resolve, join } from "node:path";
import { pathToFileURL } from "node:url";

const { default: AiSummary } = await loadModule("Components/ProcessEmail/AiSummary.jsx");
const walkText = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(walkText).join(""));
const walk = (node, fn) => (node.children ?? []).forEach((child) => { fn(child); walk(child, fn); });
const { MailboxSummary } = await loadPageModule('ProcessEmail/Inbox.jsx');
const nodes = (tree, type) => { const result = []; walk(tree, node => { if (node.type === type) result.push(node); }); return result; };

test('first visit explains missing history while an explicit period remains available', () => {
    const tree = render(React.createElement(MailboxSummary, { period: { from: null, to: '2026-10-06T09:00:00Z', first_visit: true } }));
    assert.match(walkText(tree), /primeiro período/);
    assert.equal(nodes(tree, 'button')[0].props.disabled, true);
    const input = nodes(tree, 'input')[0];
    act(() => input.props.onChange({ target: { value: '2026-10-01T09:00' } }));
    assert.equal(nodes(tree, 'button')[1].props.disabled, false);
    assert.match(walkText(tree), /fio partilhado/);
    assert.match(walkText(tree), /Anexos não são incluídos/);
});

test('last visit period is labelled and explicit reversed dates disable only the manual action', () => {
    const tree = render(React.createElement(MailboxSummary, { period: { from: '2026-10-01T09:00:00Z', to: '2026-10-06T09:00:00Z', first_visit: false } }));
    assert.match(walkText(tree), /Período desde a última visita/);
    assert.equal(nodes(tree, 'button')[0].props.disabled, false);
    act(() => nodes(tree, 'input')[0].props.onChange({ target: { value: '2026-10-10T09:00' } }));
    assert.equal(nodes(tree, 'button')[1].props.disabled, true);
    assert.equal(nodes(tree, 'button')[0].props.disabled, false);
});

test("rendered completed summary exposes factual text, period and partial coverage", () => {
    const tree = render(React.createElement(AiSummary, {
        payload: { type: "period", from: "2026-10-01T09:00:00Z", to: "2026-10-06T09:00:00Z" },
        initial: { status: "completed", text: "Duas mensagens recebidas.", from: "2026-10-01T09:00:00Z", to: "2026-10-06T09:00:00Z", generated_at: "2026-10-06T09:05:00Z", coverage: { total: 8, selected: 5, partial: true, truncated: true } },
    }));
    const text = walkText(tree);
    assert.match(text, /Duas mensagens recebidas/);
    assert.match(text, /5 de 8 emails/);
    assert.match(text, /cobertura parcial/);
    assert.match(text, /limite atingido/);
    assert.match(text, /Período:/);
});

test("completed state offers regeneration and failed state offers retry", () => {
    const completed = render(React.createElement(AiSummary, { payload: { type: "single_email", source_id: 1 }, initial: { status: "completed", text: "ok" } }));
    const failed = render(React.createElement(AiSummary, { payload: { type: "single_email", source_id: 1 }, initial: { status: "failed" } }));
    const labels = (tree) => { const found = []; walk(tree, n => { if (n.type === "button") found.push(walkText(n)); }); return found.join(" "); };
    assert.match(labels(completed), /Resumir de novo/);
    assert.match(labels(failed), /Tentar novamente/);
});

test("timeline only offers eligible summaries for authorized visible sources", async () => {
    const { Entry } = await loadModule("Components/ProcessManagement/ProcessTimeline.jsx");
    const base = { key: "email:1", id: 1, source: "email", at: "2026-10-06T09:00:00Z", at_formatted: "06/10/2026 09:00", author: { name: "Gestor", role: "" }, title: "Assunto", body: "Texto sintético", preview: "Texto sintético", meta: {} };
    const labels = (tree) => { const result = []; walk(tree, n => { if (n.type === "button") result.push(walkText(n)); }); return result.join(" "); };
    const renderEntry = (item, aiEnabled = true) => render(React.createElement(Entry, { item, aiEnabled, expanded: true, onToggle() {}, canReply: false, onReply() {}, onSaveAttachment() {}, saveCategoryOptions: [], holderOptions: [] }));
    assert.match(labels(renderEntry(base)), /Resumir com IA/);
    assert.doesNotMatch(labels(renderEntry(base, false)), /Resumir com IA/);
    assert.doesNotMatch(labels(renderEntry({ ...base, meta: { purged: true } })), /Resumir com IA/);
    assert.doesNotMatch(labels(renderEntry({ ...base, meta: { truncated: true } })), /Resumir com IA/);
    assert.doesNotMatch(labels(renderEntry({ ...base, source: "platform", body: "", preview: "", meta: { subject: "" }, status: { key: "failed" } })), /Resumir com IA/);
    assert.doesNotMatch(labels(renderEntry({ ...base, source: "platform", body: "", preview: "", meta: {}, title: "Título gerado" })), /Resumir com IA/);
});

const directory = bundleDir('email-summary-');
const axiosStub = join(directory, 'axios.js');
const inertiaStub = join(directory, 'inertia.js');
fs.writeFileSync(axiosStub, 'export default {post(...args){return globalThis.__summaryAxios.post(...args)},get(...args){return globalThis.__summaryAxios.get(...args)}};');
fs.writeFileSync(inertiaStub, 'export function usePage(){return {props:{auth:{user:{id:globalThis.__summaryUserId ?? null}}}}}');
const bundle = join(directory, 'component.mjs');
await build({ entryPoints: [resolve('resources/js/Components/ProcessEmail/AiSummary.jsx')], outfile: bundle,
    bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    external: ['react', 'react/jsx-runtime'], alias: { '@': resolve('resources/js'), axios: axiosStub, '@inertiajs/react': inertiaStub } });
const FunctionalSummary = (await import(pathToFileURL(bundle).href)).default;

test("same-tick double click creates one request", async () => {
    let calls = 0;
    globalThis.__summaryUserId = 41;
    globalThis.__summaryAxios = { post: async () => { calls += 1; return { data: { id: 9, status: 'completed', text: 'ok' } }; }, get: async () => assert.fail('no poll') };
    try {
        const tree = render(React.createElement(FunctionalSummary, { payload: { type: 'single_email', source_id: 9 } }));
        await act(async () => { const b = find(tree, 'button'); await Promise.all([b.props.onClick(), b.props.onClick()]); });
        assert.equal(calls, 1);
    } finally { delete globalThis.__summaryAxios; delete globalThis.__summaryUserId; }
});

test("stored summary resumes with GET, isolates users, and clears on 404", async () => {
    const saved = globalThis.sessionStorage;
    const data = new Map();
    globalThis.sessionStorage = { getItem: k => data.get(k) ?? null, setItem: (k, v) => data.set(k, v), removeItem: k => data.delete(k) };
    globalThis.__summaryUserId = 7;
    const key = `lf-email-ai-summary:7:${JSON.stringify({ type: 'single_email', source_id: 3 })}`;
    data.set(key, '22');
    let posts = 0; let gets = 0;
    globalThis.__summaryAxios = { post: async () => { posts += 1; return { data: { status: 'completed' } }; }, get: async () => { gets += 1; throw { response: { status: 404 } }; } };
    try {
        render(React.createElement(FunctionalSummary, { payload: { type: 'single_email', source_id: 3 } }));
        await act(async () => {});
        assert.equal(gets, 1); assert.equal(posts, 0); assert.equal(data.has(key), false);
        data.set(key, '22');
        globalThis.__summaryUserId = 8;
        render(React.createElement(FunctionalSummary, { payload: { type: 'single_email', source_id: 3 } }));
        await act(async () => {});
        assert.equal(posts, 0); assert.equal(gets, 1);
    } finally { globalThis.sessionStorage = saved; delete globalThis.__summaryAxios; delete globalThis.__summaryUserId; }
});

test("pending ID survives remount and completes without another POST", async () => {
    const saved = globalThis.sessionStorage;
    const originalTimer = globalThis.setTimeout;
    const originalClear = globalThis.clearTimeout;
    const data = new Map(); const timers = [];
    globalThis.sessionStorage = { getItem: k => data.get(k) ?? null, setItem: (k, v) => data.set(k, v), removeItem: k => data.delete(k) };
    globalThis.setTimeout = fn => { timers.push(fn); return timers.length; };
    globalThis.clearTimeout = () => {};
    let posts = 0; let gets = 0;
    globalThis.__summaryAxios = {
        post: async () => { posts++; return { data: { id: 23, status: 'pending' } }; },
        get: async () => { gets++; return { data: { id: 23, status: gets === 1 ? 'pending' : 'completed', text: 'Só texto sintético.' } }; },
    };
    let show;
    function Host() {
        const [visible, setVisible] = React.useState(true); show = setVisible;
        return visible ? React.createElement(FunctionalSummary, { userId: 9, payload: { type: 'single_email', source_id: 23 } }) : null;
    }
    try {
        const tree = render(React.createElement(Host));
        await act(async () => { await find(tree, 'button').props.onClick(); });
        assert.equal(posts, 1);
        assert.deepEqual([...data.values()], ['23']);
        act(() => show(false)); act(() => show(true));
        await act(async () => {});
        assert.match(walkText(tree), /A preparar o resumo/);
        await act(async () => { await timers.shift()(); }); // cancelled old timer must not GET
        assert.equal(gets, 1);
        await act(async () => { await timers.shift()(); });
        assert.match(walkText(tree), /Só texto sintético/);
        assert.equal(posts, 1); assert.equal(gets, 2);
        act(() => show(false));
    } finally {
        globalThis.sessionStorage = saved; globalThis.setTimeout = originalTimer; globalThis.clearTimeout = originalClear;
        delete globalThis.__summaryAxios;
    }
});

test("mailbox snapshot is retained in the reload URL and equal manual bounds disable action", () => {
    const saved = globalThis.window;
    let replaced;
    globalThis.window = { location: { href: 'http://127.0.0.1/processos/email?por_ler=1' }, history: { state: { keep: true }, replaceState: (state, _title, url) => { replaced = { state, url: String(url) }; } } };
    try {
        const tree = render(React.createElement(MailboxSummary, { userId: 77, period: { from: '2026-10-01T09:00:00Z', to: '2026-10-06T09:00:00Z', snapshot: 'opaque-user-bound-token' } }));
        assert.deepEqual(replaced.state, { keep: true });
        assert.equal(new URL(replaced.url).searchParams.get('summary_visit'), 'opaque-user-bound-token');
        assert.equal(new URL(replaced.url).searchParams.get('por_ler'), '1');
        act(() => nodes(tree, 'input')[0].props.onChange({ target: { value: nodes(tree, 'input')[1].props.value } }));
        assert.equal(nodes(tree, 'button')[1].props.disabled, true);
    } finally { globalThis.window = saved; }
});

test("manual period survives remount with only user-scoped dates retained", () => {
    const saved = globalThis.sessionStorage;
    const data = new Map();
    globalThis.sessionStorage = { getItem: k => data.get(k) ?? null, setItem: (k, v) => data.set(k, v), removeItem: k => data.delete(k) };
    const period = { from: '2026-10-01T09:00:00Z', to: '2026-10-06T09:00:00Z' };
    try {
        const first = render(React.createElement(MailboxSummary, { userId: 91, period }));
        act(() => nodes(first, 'input')[0].props.onChange({ target: { value: '2026-09-01T10:00' } }));
        act(() => nodes(first, 'input')[1].props.onChange({ target: { value: '2026-09-02T10:00' } }));
        const refreshed = render(React.createElement(MailboxSummary, { userId: 91, period }));
        assert.deepEqual(nodes(refreshed, 'input').map(n => n.props.value), ['2026-09-01T10:00', '2026-09-02T10:00']);
        assert.deepEqual(JSON.parse([...data.values()][0]), { from: '2026-09-01T10:00', to: '2026-09-02T10:00' });
        const other = render(React.createElement(MailboxSummary, { userId: 92, period }));
        assert.notEqual(nodes(other, 'input')[0].props.value, '2026-09-01T10:00');
    } finally { globalThis.sessionStorage = saved; }
});

test("click waits for status, renders coverage, and retry never echoes a remote error", async () => {
    const originalTimer = globalThis.setTimeout;
    const originalClear = globalThis.clearTimeout;
    const timers = [];
    globalThis.setTimeout = fn => { timers.push(fn); return timers.length; };
    globalThis.clearTimeout = () => {};
    let fail = false;
    globalThis.__summaryAxios = {
        post: async (_url, body) => {
            assert.match(_url, /process-email.ai-summary$/);
            assert.equal(body.source_type, 'process_email');
            assert.equal(body.source_id, 17);
            assert.deepEqual(Object.keys(body).sort(), ['regenerate', 'source_id', 'source_type', 'type']);
            return { data: { id: 5, status: 'pending' } };
        },
        get: async (url) => {
            assert.match(url, /process-email.ai-summary-status$/);
            if (fail) throw { response: { status: 500, data: { message: 'SECRET_CUSTOMER_TEXT' } } };
            return { data: { id: 5, status: 'completed', text: 'Resposta sintética.', coverage: { total: 87, selected: 40, partial: true } } };
        },
    };
    try {
        const tree = render(React.createElement(FunctionalSummary, { payload: { type: 'single_email', source_type: 'process_email', source_id: 17 } }));
        await act(async () => { await find(tree, 'button').props.onClick(); });
        assert.match(walkText(tree), /A preparar o resumo/);
        assert.equal(find(tree, 'button').props.disabled, true);
        await act(async () => { await timers.shift()(); });
        assert.match(walkText(tree), /Resposta sintética/);
        assert.match(walkText(tree), /40 de 87 emails/);
        fail = true;
        await act(async () => { await find(tree, 'button').props.onClick(); });
        await act(async () => { await timers.shift()(); });
        assert.doesNotMatch(walkText(tree), /SECRET_CUSTOMER_TEXT|Resposta sintética/);
        assert.match(walkText(tree), /Tenta novamente/);
        fail = false;
        await act(async () => { await find(tree, 'button').props.onClick(); });
        await act(async () => { await timers.shift()(); });
        assert.match(walkText(tree), /Resposta sintética/);
    } finally {
        globalThis.setTimeout = originalTimer;
        globalThis.clearTimeout = originalClear;
        delete globalThis.__summaryAxios;
    }
});

test("changing selected email while a request is in flight discards the old result", async () => {
    let changeEmail;
    let resolveOld;
    globalThis.__summaryAxios = { post: () => new Promise(resolve => { resolveOld = resolve; }), get: async () => assert.fail('Old result must not poll') };
    function Host() {
        const [sourceId, setSourceId] = React.useState(1);
        changeEmail = setSourceId;
        return React.createElement(FunctionalSummary, { payload: { type: 'single_email', source_type: 'process_email', source_id: sourceId } });
    }
    try {
        const tree = render(React.createElement(Host));
        let oldRequest;
        act(() => { oldRequest = find(tree, 'button').props.onClick(); });
        act(() => changeEmail(2));
        await act(async () => { resolveOld({ data: { status: 'completed', text: 'OLD_EMAIL_SECRET' } }); await oldRequest; });
        assert.doesNotMatch(walkText(tree), /OLD_EMAIL_SECRET/);
        assert.equal(find(tree, 'button').props.disabled, false);
    } finally { delete globalThis.__summaryAxios; }
});
