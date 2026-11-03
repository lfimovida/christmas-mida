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
import { route as ziggyRoute } from '../../vendor/tightenco/ziggy/dist/index.js';

const { default: AiSummary } = await loadModule("Components/ProcessEmail/AiSummary.jsx");
const walkText = (node) => (node.text !== undefined ? node.text : (node.children ?? []).map(walkText).join(""));
const walk = (node, fn) => (node.children ?? []).forEach((child) => { fn(child); walk(child, fn); });
const { MailboxSummary, withSummaryVisit } = await loadPageModule('ProcessEmail/Inbox.jsx');
const { emailSummaryPeriodError, staticSummaryError } = await loadModule('lib/emailAiSummary.js');
const nodes = (tree, type) => { const result = []; walk(tree, node => { if (node.type === type) result.push(node); }); return result; };

test('manual period defaults to the last 24 hours independently of the previous visit', () => {
    for (const from of [null, '2026-10-01T12:00:00Z']) {
        const end = '2026-10-26T12:00:00Z';
        const tree = render(React.createElement(MailboxSummary, { period: { from, to: end, first_visit: !from }, now: Date.parse(end) }));
        const inputs = nodes(tree, 'input');
        assert.equal(new Date(inputs[1].props.value).getTime(), Date.parse(end));
        assert.equal(new Date(inputs[1].props.value) - new Date(inputs[0].props.value), 24 * 60 * 60 * 1000);
        assert.equal(nodes(tree, 'button')[1].props.disabled, false);
        assert.equal(nodes(tree, 'button')[0].props.disabled, !from);
    }
});

test('first visit explains missing history while an explicit period remains available', () => {
    const tree = render(React.createElement(MailboxSummary, { period: { from: null, to: '2026-10-06T09:00:00Z', first_visit: true } }));
    assert.match(walkText(tree), /Ainda não existe uma visita anterior.*primeiro resumo/);
    assert.equal(nodes(tree, 'button')[0].props.disabled, true);
    assert.equal(walkText(nodes(tree, 'button')[0]), 'Resumir desde a última visita');
    assert.equal(walkText(nodes(tree, 'button')[1]), 'Resumir período');
    const input = nodes(tree, 'input')[0];
    act(() => input.props.onChange({ target: { value: '2026-10-01T09:00' } }));
    assert.equal(nodes(tree, 'button')[1].props.disabled, false);
    // LF-1551 — the whole mailbox by default; the old selection is an option.
    assert.match(walkText(tree), /todos os emails da tua caixa no período, recebidos e enviados, ligados ou não a um processo/);
    assert.match(walkText(tree), /Os anexos ficam fora/);
});

test('LF-1551: both period summaries ask for the whole mailbox unless «Só emails ligados a processos» is ticked', () => {
    // Each AiSummary looks up its remembered summary by its exact payload: the keys say what it will POST.
    const saved = globalThis.sessionStorage; const keys = [];
    globalThis.sessionStorage = { getItem: k => { keys.push(k); return null; }, setItem() {}, removeItem() {} };
    try {
        const tree = render(React.createElement(MailboxSummary, { userId: 7, period: { from: '2026-10-01T09:00:00Z', to: '2026-10-06T09:00:00Z', first_visit: false } }));
        const payloads = () => keys.filter(k => k.startsWith('lf-email-ai-summary:7:')).map(k => JSON.parse(k.slice('lf-email-ai-summary:7:'.length)));
        assert.match(walkText(tree), /Só emails ligados a processos/);
        assert.equal(payloads().length, 2);
        assert.ok(payloads().every(p => p.type === 'period' && p.scope === 'mailbox'));
        keys.length = 0;
        act(() => nodes(tree, 'input').find(node => node.props.type === 'checkbox').props.onChange({ target: { checked: true } }));
        assert.equal(payloads().length, 2);
        assert.ok(payloads().every(p => p.scope === 'linked'));
    } finally { globalThis.sessionStorage = saved; }
});

test('last visit period is labelled and explicit reversed dates disable only the manual action', () => {
    const tree = render(React.createElement(MailboxSummary, { period: { from: '2026-10-01T09:00:00Z', to: '2026-10-06T09:00:00Z', first_visit: false } }));
    assert.match(walkText(tree), /Desde a última visita/);
    assert.equal(nodes(tree, 'button')[0].props.disabled, false);
    act(() => nodes(tree, 'input')[0].props.onChange({ target: { value: '2026-10-10T09:00' } }));
    assert.equal(nodes(tree, 'button')[1].props.disabled, true);
    assert.equal(nodes(tree, 'button')[0].props.disabled, false);
});

test('manual interval validation preserves the backend tolerance and compares absolute instants', () => {
    const now = Date.parse('2026-10-14T15:00:00+01:00');
    assert.equal(emailSummaryPeriodError('2026-10-13T00:00:00+01:00', '2026-10-14T23:59:00+01:00', now), 'A data de fim não pode ser posterior à data atual.');
    for (const from of ['2026-10-12T14:07:00+01:00', '2026-10-13T00:00:00+01:00']) {
        assert.equal(emailSummaryPeriodError(from, '2026-10-14T14:59:00+01:00', now), null);
    }
    assert.equal(emailSummaryPeriodError('2026-10-13T23:00:00Z', '2026-10-14T15:01:00+01:00', now), null);
    assert.match(emailSummaryPeriodError('2026-10-14T14:00:00Z', '2026-10-14T15:00:00+01:00', now), /anterior/);
    assert.equal(emailSummaryPeriodError('2026-10-24T23:00:00Z', '2026-10-25T04:00:00Z', Date.parse('2026-10-27T12:00:00Z')), null);
});

test('future manual end is explained inline, blocks submission and leaves selected dates intact', () => {
    const tree = render(React.createElement(MailboxSummary, { period: { from: '2026-10-13T00:00:00+01:00', to: '2026-10-14T14:59:00+01:00' }, now: Date.parse('2026-10-14T15:00') }));
    act(() => nodes(tree, 'input')[1].props.onChange({ target: { value: '2026-10-14T23:59' } }));
    assert.equal(nodes(tree, 'input')[1].props.value, '2026-10-14T23:59');
    assert.equal(nodes(tree, 'input')[1].props['aria-invalid'], true);
    assert.equal(nodes(tree, 'button')[1].props.disabled, true);
    assert.equal(nodes(tree, 'button')[0].props.disabled, false);
    assert.match(walkText(tree), /A data de fim não pode ser posterior à data atual/);
    act(() => nodes(tree, 'input')[1].props.onChange({ target: { value: '2026-10-14T14:59' } }));
    assert.equal(nodes(tree, 'button')[1].props.disabled, false);
});

test('only known date validation errors are presented, provider details remain private', () => {
    const known = 'A data de fim não pode ser posterior à data atual.';
    assert.equal(staticSummaryError({ response: { status: 422, data: { errors: { summary: [known] } } } }), known);
    for (const status of [422, 500]) {
        assert.equal(staticSummaryError({ response: { status, data: { errors: { summary: ['PRIVATE_PROVIDER_TEXT'] }, message: 'PRIVATE_PROVIDER_TEXT' } } }), 'Não foi possível gerar o resumo agora. Tenta novamente.');
    }
});

test("rendered completed summary exposes factual text, period and partial coverage", () => {
    const tree = render(React.createElement(AiSummary, {
        payload: { type: "period", from: "2026-10-01T09:00:00Z", to: "2026-10-06T09:00:00Z" },
        initial: { status: "completed", text: "Duas mensagens recebidas.", from: "2026-10-01T09:00:00Z", to: "2026-10-06T09:00:00Z", generated_at: "2026-10-06T09:05:00Z", coverage: { total: 8, selected: 5, partial: true, truncated: true } },
    }));
    const text = walkText(tree);
    assert.match(text, /Duas mensagens recebidas/);
    assert.match(text, /Resumo da MIDA/);
    assert.match(text, /5 de 8 emails/);
    assert.match(text, /Cobertura parcial/);
    assert.match(text, /3 emails não foram incluídos devido ao limite do resumo/);
    assert.match(text, /Período:/);
});

test('coverage separates unavailable process bodies from truncation limits', () => {
    const tree = render(React.createElement(AiSummary, {
        payload: { type: "period" },
        initial: { status: "completed", text: "Resumo sintético.", coverage: { total: 8, selected: 5, unavailable: 2, partial: true, truncated: true } },
    }));
    const text = walkText(tree);
    assert.match(text, /5 de 8 emails analisados/);
    assert.match(text, /2 emails sem conteúdo disponível/);
    assert.match(text, /2 emails não tinham conteúdo disponível e não foram analisados/);
    assert.match(text, /1 email não foi incluído devido ao limite do resumo/);
    assert.doesNotMatch(text, /5 de 6 emails analisados/);
});

test('summary_visit survives filter, pagination, selection and F5 URL forms', () => {
    const token = 'opaque-user-bound-token';
    const cases = [
        ['/processos/email?pasta=todos&q=abc', '/processos/email?pasta=todos&q=abc&summary_visit=opaque-user-bound-token'],
        ['/processos/email?pasta=todos&page=2', '/processos/email?pasta=todos&page=2&summary_visit=opaque-user-bound-token'],
        ['/processos/email?pasta=todos&email=42', '/processos/email?pasta=todos&email=42&summary_visit=opaque-user-bound-token'],
        ['https://example.test/processos/email?page=3#email-42', '/processos/email?page=3&summary_visit=opaque-user-bound-token#email-42'],
    ];
    for (const [href, expected] of cases) assert.equal(withSummaryVisit(href, token), expected);
});

test("completed state offers regeneration and failed state offers retry", () => {
    const completed = render(React.createElement(AiSummary, { payload: { type: "single_email", source_id: 1 }, initial: { status: "completed", text: "ok" } }));
    const failed = render(React.createElement(AiSummary, { payload: { type: "single_email", source_id: 1 }, initial: { status: "failed" } }));
    const labels = (tree) => { const found = []; walk(tree, n => { if (n.type === "button") found.push(walkText(n)); }); return found.join(" "); };
    assert.match(labels(completed), /Resumir de novo/);
    assert.match(labels(failed), /Tentar novamente/);
});

for (const [coverage, headline, note] of [
    [{ total: 1, selected: 1, partial: false }, '1 email analisado', null],
    [{ total: 4, selected: 4, partial: false }, '4 emails analisados', null],
    [{ total: 4, selected: 4, partial: true }, '4 emails analisados', 'Alguns conteúdos estavam disponíveis apenas parcialmente.'],
    [{ total: 3, selected: 2, unavailable: 1, partial: true }, '2 de 3 emails analisados', '1 email não tinha conteúdo disponível e não foi analisado.'],
    [{ total: 1, selected: 0, unavailable: 1, partial: true }, '0 de 1 email analisado', '1 email não tinha conteúdo disponível e não foi analisado.'],
    [{ total: 45, selected: 40, partial: true, truncated: 5 }, '40 de 45 emails analisados', '5 emails não foram incluídos devido ao limite do resumo.'],
]) {
    test(`coverage copy distinguishes ${headline} and partial content without inventing omissions`, () => {
        const tree = render(React.createElement(AiSummary, { payload: { type: 'single_email', source_id: 1 }, initial: { status: 'completed', text: 'Resumo sintético.', coverage } }));
        const text = walkText(tree);
        assert.ok(text.includes(headline));
        if (note) { assert.ok(text.includes(note)); assert.match(text, /Cobertura parcial/); }
        else assert.doesNotMatch(text, /Cobertura parcial|parcialmente|não foram incluídos/);
        if (coverage.selected === coverage.total) assert.doesNotMatch(text, /omitidos|restantes|limite/);
        const paragraph = nodes(tree, 'p').find(node => walkText(node) === 'Resumo sintético.');
        assert.match(paragraph.props.className, /overflow-wrap:anywhere/);
        assert.match(find(tree, 'button').props.className, /focus-visible:outline-primary/);
        assert.doesNotMatch(paragraph.props.className, /amber/);
    });
}

test('LF-1550: a failed batch says how many and which emails were not analysed, never "limit"', () => {
    const tree = render(React.createElement(AiSummary, {
        payload: { type: 'period' },
        initial: { status: 'completed', text: 'Resumo sintético.', coverage: { total: 169, selected: 129, unavailable: 0, failed: 40, partial: true, batches: 5 },
            missing: [{ sent_at: '2026-10-01T09:00:00Z', subject: 'Assunto sintético 41' }], missing_count: 40 },
    }));
    const text = walkText(tree);
    assert.match(text, /129 de 169 emails analisados/);
    assert.match(text, /40 emails não foram analisados porque o serviço de IA falhou nessa parte do resumo/);
    assert.match(text, /Emails não analisados/);
    assert.match(text, /Assunto sintético 41/);
    assert.match(text, /e mais 39/);
    assert.doesNotMatch(text, /limite do resumo/);
});

test('LF-1550: 169 of 169 reads as full coverage and pending shows the batch progress', () => {
    const done = render(React.createElement(AiSummary, { payload: { type: 'period' }, initial: { status: 'completed', text: 'Resumo sintético.', coverage: { total: 169, selected: 169, failed: 0, partial: false, batches: 5 }, missing: [], missing_count: 0 } }));
    assert.match(walkText(done), /169 emails analisados/);
    assert.doesNotMatch(walkText(done), /Cobertura parcial|Emails não analisados/);
    const pending = render(React.createElement(AiSummary, { payload: { type: 'period' }, initial: { status: 'pending', coverage: { progress: { done: 2, batches: 5 } } } }));
    assert.match(walkText(nodes(pending, 'div').find(node => node.props.role === 'status')), /A MIDA está a preparar o resumo… \(parte 3 de 5\)/);
});

test('LF-1550: the ceiling message is shown as is', () => {
    assert.equal(staticSummaryError({ response: { status: 422, data: { errors: { summary: ['Este período tem mais de 1000 emails: escolhe um período mais curto.'] } } } }), 'Este período tem mais de 1000 emails: escolhe um período mais curto.');
});

test('empty summary is a neutral state without meaningless 0 of 0 coverage', () => {
    const tree = render(React.createElement(AiSummary, { payload: { type: 'period' }, initial: { status: 'completed', text: 'Não há emails neste período.', coverage: { total: 0, selected: 0, partial: false } } }));
    assert.match(walkText(tree), /Sem emails neste período/);
    assert.match(walkText(tree), /Não foi necessário gerar um resumo/);
    assert.doesNotMatch(walkText(tree), /0 de 0|0 emails|Cobertura parcial/);
    assert.match(walkText(tree), /Resumir de novo/);
});

test('pending announces status and failed state exposes only the static error and retry action', () => {
    const pending = render(React.createElement(AiSummary, { payload: { type: 'single_email', source_id: 1 }, initial: { status: 'pending' } }));
    assert.equal(pending.children[0].props['aria-busy'], true);
    assert.match(walkText(nodes(pending, 'div').find(node => node.props.role === 'status')), /A MIDA está a preparar o resumo/);
    const failed = render(React.createElement(AiSummary, { payload: { type: 'single_email', source_id: 1 }, initial: { status: 'failed', error: 'RAW_EXCEPTION_SYNTHETIC_MARKER' } }));
    assert.equal(nodes(failed, 'p').find(node => node.props.role === 'alert') !== undefined, true);
    assert.match(walkText(failed), /Tentar novamente/);
    assert.doesNotMatch(walkText(failed), /RAW_EXCEPTION/);
});

test('manual range fields stack on narrow screens and associate invalid dates with the nearby error', () => {
    const tree = render(React.createElement(MailboxSummary, { period: { from: '2026-10-01T09:00:00Z', to: '2026-10-06T09:00:00Z' } }));
    assert.deepEqual(nodes(tree, 'h3').map(walkText), ['Desde a última visita', 'Outro período']);
    const fields = nodes(tree, 'input').filter(node => node.props.type === 'datetime-local');
    assert.ok(fields.every(node => /min-w-0 w-full max-w-full/.test(node.props.className)));
    assert.ok(nodes(tree, 'div').some(node => /grid.*sm:grid-cols-2/.test(node.props.className)));
    act(() => fields[0].props.onChange({ target: { value: '2026-10-10T09:00' } }));
    const error = nodes(tree, 'p').find(node => node.props.id);
    assert.match(walkText(error), /A data inicial/);
    for (const field of nodes(tree, 'input').filter(node => node.props.type === 'datetime-local')) {
        assert.equal(field.props['aria-invalid'], true);
        assert.equal(field.props['aria-describedby'], error.props.id);
    }
});

test("timeline only offers eligible summaries for authorized visible sources", async () => {
    const { Entry } = await loadModule("Components/ProcessManagement/ProcessTimeline.jsx");
    const base = { key: "email:1", id: 1, source: "email", at: "2026-10-06T09:00:00Z", at_formatted: "06/10/2026 09:00", author: { name: "Gestor", role: "" }, title: "Assunto", body: "Texto sintético", preview: "Texto sintético", meta: {} };
    const labels = (tree) => { const result = []; walk(tree, n => { if (n.type === "button") result.push(walkText(n)); }); return result.join(" "); };
    const renderEntry = (item, aiEnabled = true) => render(React.createElement(Entry, { item, aiEnabled, expanded: true, onToggle() {}, canReply: false, onReply() {}, onSaveAttachment() {}, saveCategoryOptions: [], holderOptions: [] }));
    assert.match(labels(renderEntry(base)), /Resumir este email com a MIDA/);
    assert.doesNotMatch(labels(renderEntry(base, false)), /Resumir este email com a MIDA/);
    assert.doesNotMatch(labels(renderEntry({ ...base, meta: { purged: true } })), /Resumir este email com a MIDA/);
    assert.doesNotMatch(labels(renderEntry({ ...base, meta: { truncated: true } })), /Resumir este email com a MIDA/);
    assert.doesNotMatch(labels(renderEntry({ ...base, source: "platform", body: "", preview: "", meta: { subject: "" }, status: { key: "failed" } })), /Resumir este email com a MIDA/);
    assert.doesNotMatch(labels(renderEntry({ ...base, source: "platform", body: "", preview: "", meta: {}, title: "Título gerado" })), /Resumir com a MIDA/);
});

const directory = bundleDir('email-summary-');
const axiosStub = join(directory, 'axios.js');
const inertiaStub = join(directory, 'inertia.js');
fs.writeFileSync(axiosStub, 'export default {post(...args){return globalThis.__summaryAxios.post(...args)},get(...args){return globalThis.__summaryAxios.get(...args)}};');
fs.writeFileSync(inertiaStub, 'import React from "react"; export function Link({href, children, ...props}){return React.createElement("a", {href, ...props}, children)} export function usePage(){return {props:{auth:{user:{id:globalThis.__summaryUserId ?? null}}}}}');
const bundle = join(directory, 'component.mjs');
await build({ entryPoints: [resolve('resources/js/Components/ProcessEmail/AiSummary.jsx')], outfile: bundle,
    bundle: true, format: 'esm', platform: 'node', jsx: 'automatic', logLevel: 'silent',
    external: ['react', 'react/jsx-runtime'], alias: { '@': resolve('resources/js'), axios: axiosStub, '@inertiajs/react': inertiaStub } });
const FunctionalSummary = (await import(pathToFileURL(bundle).href)).default;
const { getEmailSummary: guardedStatus } = await loadModule('lib/emailAiSummary.js');

// Use real Ziggy validation: the old inert route stub accepted "undefined".
const statusRoute = 'process-email.ai-summary-status';
const ziggyConfig = { url: 'http://127.0.0.1:8095', port: 8095, defaults: {}, routes: {
    [statusRoute]: { uri: 'processos/email/resumos-ia/{summaryId}', methods: ['GET'], wheres: { summaryId: '[0-9]+' } },
} };
const refreshPayload = { type: 'single_email', source_type: 'process_email', source_id: 1283 };
const refreshKey = `lf-email-ai-summary:314:${JSON.stringify(refreshPayload)}`;
const storedSummary = (summaryId) => JSON.stringify({ summaryId, userId: '314', contextKey: JSON.stringify(refreshPayload) });

test('status helper rejects invalid IDs before calling route even outside the component', async () => {
    const savedRoute = globalThis.route; let routes = 0;
    globalThis.route = () => { routes++; assert.fail('invalid IDs cannot reach Ziggy'); };
    try {
        for (const value of [undefined, null, 'undefined', '', 0, -1, 1.5, true, {}, '1e2', ' 37 ', Number.MAX_SAFE_INTEGER + 1]) {
            await assert.rejects(guardedStatus(value), /Invalid email summary ID/);
        }
        assert.equal(routes, 0);
    } finally { globalThis.route = savedRoute; }
});

for (const [label, stored] of [
    ['missing summaryId', JSON.stringify({ userId: '314', contextKey: JSON.stringify(refreshPayload) })],
    ['summaryId undefined', storedSummary(undefined)],
    ['summaryId string undefined', storedSummary('undefined')],
    ['legacy string undefined', 'undefined'],
    ['invalid JSON', '{broken'],
    ['zero ID', storedSummary(0)],
    ['negative ID', storedSummary(-1)],
    ['fractional ID', storedSummary(1.5)],
    ['unsafe integer ID', storedSummary(Number.MAX_SAFE_INTEGER + 1)],
    ['another user', JSON.stringify({ summaryId: 23, userId: '315', contextKey: JSON.stringify(refreshPayload) })],
    ['another context', JSON.stringify({ summaryId: 23, userId: '314', contextKey: 'another-email' })],
]) {
    test(`F5 with ${label} storage renders idle without constructing a status route`, async () => {
        const savedStorage = globalThis.sessionStorage; const savedRoute = globalThis.route;
        const data = new Map([[refreshKey, stored]]); let routes = 0; let gets = 0; let posts = 0;
        globalThis.sessionStorage = { getItem: k => data.get(k) ?? null, setItem: (k, v) => data.set(k, v), removeItem: k => data.delete(k) };
        globalThis.route = (name, params) => { routes++; return ziggyRoute(name, params, true, ziggyConfig); };
        globalThis.__summaryAxios = { get: async () => { gets++; return { data: { id: 23, status: 'pending' } }; }, post: async () => { posts++; } };
        try {
            const tree = render(React.createElement(FunctionalSummary, { userId: 314, payload: refreshPayload }));
            await act(async () => {});
            assert.equal(routes, 0); assert.equal(gets, 0); assert.equal(posts, 0);
            assert.equal(data.has(refreshKey), false);
            assert.equal(find(tree, 'button').props.disabled, false);
            assert.match(walkText(tree), /Resumir com a MIDA/);
        } finally { globalThis.sessionStorage = savedStorage; globalThis.route = savedRoute; delete globalThis.__summaryAxios; }
    });
}

test('F5 resumes valid pending ID through real Ziggy, then completes without POST', async () => {
    const savedStorage = globalThis.sessionStorage; const savedRoute = globalThis.route;
    const savedTimer = globalThis.setTimeout; const savedClear = globalThis.clearTimeout;
    const data = new Map([[refreshKey, storedSummary(37)]]); const ids = []; const timers = []; let posts = 0; let gets = 0;
    globalThis.sessionStorage = { getItem: k => data.get(k) ?? null, setItem: (k, v) => data.set(k, v), removeItem: k => data.delete(k) };
    globalThis.setTimeout = fn => { timers.push(fn); return timers.length; }; globalThis.clearTimeout = () => {};
    globalThis.route = (name, params) => { ids.push(params.summaryId); return ziggyRoute(name, params, true, ziggyConfig); };
    globalThis.__summaryAxios = {
        post: async () => { posts++; },
        get: async url => { assert.equal(url, 'http://127.0.0.1:8095/processos/email/resumos-ia/37'); gets++; return { data: { id: 37, status: gets === 1 ? 'pending' : 'completed', text: 'SYNTHETIC_RESULT_NOT_FOR_STORAGE' } }; },
    };
    let hide;
    function Host() { const [show, setShow] = React.useState(true); hide = () => setShow(false); return show ? React.createElement(FunctionalSummary, { userId: 314, payload: refreshPayload }) : null; }
    try {
        const tree = render(React.createElement(Host)); await act(async () => {});
        assert.match(walkText(tree), /A MIDA está a preparar o resumo/);
        await act(async () => { await timers.shift()(); });
        assert.match(walkText(tree), /SYNTHETIC_RESULT_NOT_FOR_STORAGE/);
        assert.equal(posts, 0); assert.equal(gets, 2); assert.deepEqual(ids, [37, 37]);
        assert.doesNotMatch(data.get(refreshKey), /SYNTHETIC_RESULT_NOT_FOR_STORAGE/);
        act(() => hide());
    } finally { globalThis.sessionStorage = savedStorage; globalThis.route = savedRoute; globalThis.setTimeout = savedTimer; globalThis.clearTimeout = savedClear; delete globalThis.__summaryAxios; }
});

test('F5 with valid ID and 404 clears storage and leaves a recoverable action', async () => {
    const savedStorage = globalThis.sessionStorage; const savedRoute = globalThis.route;
    const data = new Map([[refreshKey, storedSummary('37')]]); const ids = []; let posts = 0;
    globalThis.sessionStorage = { getItem: k => data.get(k) ?? null, setItem: (k, v) => data.set(k, v), removeItem: k => data.delete(k) };
    globalThis.route = (name, params) => { ids.push(params.summaryId); return ziggyRoute(name, params, true, ziggyConfig); };
    globalThis.__summaryAxios = { post: async () => { posts++; }, get: async () => { throw { response: { status: 404 } }; } };
    try {
        const tree = render(React.createElement(FunctionalSummary, { userId: 314, payload: refreshPayload })); await act(async () => {});
        assert.deepEqual(ids, [37]); assert.equal(posts, 0); assert.equal(data.has(refreshKey), false);
        assert.equal(find(tree, 'button').props.disabled, false); assert.match(walkText(tree), /Não tens acesso/);
    } finally { globalThis.sessionStorage = savedStorage; globalThis.route = savedRoute; delete globalThis.__summaryAxios; }
});

test('a response without a valid ID cannot contaminate storage and crash the next F5', async () => {
    const savedStorage = globalThis.sessionStorage; const savedRoute = globalThis.route;
    const data = new Map(); let statusRoutes = 0;
    globalThis.sessionStorage = { getItem: k => data.get(k) ?? null, setItem: (k, v) => data.set(k, v), removeItem: k => data.delete(k) };
    globalThis.route = (name, params) => { if (name === statusRoute) { statusRoutes++; return ziggyRoute(name, params, true, ziggyConfig); } return '/processos/email/resumos-ia'; };
    globalThis.__summaryAxios = { post: async () => ({ data: '<html>synthetic non-summary response</html>' }), get: async () => assert.fail('no status call') };
    try {
        const tree = render(React.createElement(FunctionalSummary, { userId: 314, payload: refreshPayload, initial: { id: 37, status: 'completed', text: 'ok' } }));
        await act(async () => { await find(tree, 'button').props.onClick(); });
        assert.equal(data.size, 0); assert.match(walkText(tree), /Não foi possível/);
        const refreshed = render(React.createElement(FunctionalSummary, { userId: 314, payload: refreshPayload })); await act(async () => {});
        assert.equal(statusRoutes, 0); assert.equal(find(refreshed, 'button').props.disabled, false);
    } finally { globalThis.sessionStorage = savedStorage; globalThis.route = savedRoute; delete globalThis.__summaryAxios; }
});

test('a restored status response with another ID is rejected without polling or persisting its text', async () => {
    const savedStorage = globalThis.sessionStorage; const savedRoute = globalThis.route;
    const data = new Map([[refreshKey, storedSummary(37)]]); let gets = 0;
    globalThis.sessionStorage = { getItem: k => data.get(k) ?? null, setItem: (k, v) => data.set(k, v), removeItem: k => data.delete(k) };
    globalThis.route = (name, params) => ziggyRoute(name, params, true, ziggyConfig);
    globalThis.__summaryAxios = { post: async () => assert.fail('no POST'), get: async () => { gets++; return { data: { id: 38, status: 'pending', text: 'WRONG_CONTEXT_SYNTHETIC_TEXT' } }; } };
    try {
        const tree = render(React.createElement(FunctionalSummary, { userId: 314, payload: refreshPayload })); await act(async () => {});
        assert.equal(gets, 1); assert.equal(data.has(refreshKey), false);
        assert.equal(find(tree, 'button').props.disabled, false);
        assert.match(walkText(tree), /Não foi possível/); assert.doesNotMatch(walkText(tree), /WRONG_CONTEXT/);
    } finally { globalThis.sessionStorage = savedStorage; globalThis.route = savedRoute; delete globalThis.__summaryAxios; }
});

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
        assert.deepEqual(JSON.parse([...data.values()][0]), { summaryId: 23, userId: '9', contextKey: JSON.stringify({ type: 'single_email', source_id: 23 }) });
        act(() => show(false)); act(() => show(true));
        await act(async () => {});
        assert.match(walkText(tree), /A MIDA está a preparar o resumo/);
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
        assert.deepEqual(nodes(refreshed, 'input').filter(n => n.props.type === 'datetime-local').map(n => n.props.value), ['2026-09-01T10:00', '2026-09-02T10:00']);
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
        assert.match(walkText(tree), /A MIDA está a preparar o resumo/);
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

test('visible retry button recovers from a failed request and blocks simultaneous retries', async () => {
    let resolveRequest;
    let posts = 0;
    globalThis.__summaryAxios = {
        post: () => { posts++; return posts === 1 ? Promise.reject({ response: { status: 503 } }) : new Promise(resolve => { resolveRequest = resolve; }); },
        get: async () => assert.fail('A completed retry does not need polling'),
    };
    try {
        const tree = render(React.createElement(FunctionalSummary, { payload: { type: 'single_email', source_type: 'process_email', source_id: 1 } }));
        await act(async () => { await find(tree, 'button').props.onClick(); });
        assert.match(walkText(tree), /Tentar novamente/);
        assert.match(find(tree, 'button').props.className, /bg-accent/);
        assert.match(find(tree, 'button').props.className, /text-accent-foreground/);
        const retry = find(tree, 'button').props.onClick;
        let inFlight;
        act(() => { inFlight = retry(); retry(); });
        assert.equal(posts, 2);
        assert.equal(find(tree, 'button').props.disabled, true);
        assert.equal(find(tree, 'button').props['aria-busy'], true);
        assert.match(walkText(tree), /A resumir/);
        await act(async () => { resolveRequest({ data: { id: 81, status: 'failed' } }); await inFlight; });
        assert.match(walkText(tree), /Não foi possível gerar o resumo agora/);
        assert.match(walkText(tree), /Tentar novamente/);
        act(() => { inFlight = find(tree, 'button').props.onClick(); });
        await act(async () => { resolveRequest({ data: { id: 81, status: 'completed', text: 'Resposta baseada no email.' } }); await inFlight; });
        assert.match(walkText(tree), /Resposta baseada no email/);
        assert.equal(posts, 3);
        assert.equal(find(tree, 'button').props.disabled, false);
    } finally { delete globalThis.__summaryAxios; }
});

test('#787 review MED-4: the mailbox summary says it reads only synced emails, since when, and the caps', () => {
    const tree = render(React.createElement(MailboxSummary, { userId: 5, indexSince: '2026-09-30T08:00:00Z', period: { from: '2026-10-01T09:00:00Z', to: '2026-10-06T09:00:00Z' } }));
    const text = walkText(tree);
    assert.match(text, /Só entram os emails já sincronizados na plataforma \(desde 30\/09\/2026\)/);
    assert.match(text, /até 1000 emails por resumo/);
    assert.match(text, /o texto de cada email é cortado a 2000 caracteres/);
    const none = walkText(render(React.createElement(MailboxSummary, { userId: 5, indexSince: null, period: { from: '2026-10-01T09:00:00Z', to: '2026-10-06T09:00:00Z' } })));
    assert.match(none, /Ainda não há emails sincronizados/);
});

test('#787 review MED-4: a whole-mailbox summary reads «Resumo dos N emails sincronizados (desde …)»', () => {
    const tree = render(React.createElement(AiSummary, { payload: { type: 'period' }, initial: { status: 'completed', text: 'Resumo sintético.',
        indexed_since: '2026-09-30T08:00:00Z', coverage: { total: 12, selected: 12, failed: 0, unavailable: 0, partial: false, batches: 1 }, missing: [], missing_count: 0 } }));
    assert.match(walkText(tree), /Resumo dos 12 emails sincronizados \(desde 30\/09\/2026\)/);
    const partial = render(React.createElement(AiSummary, { payload: { type: 'period' }, initial: { status: 'completed', text: 'Resumo sintético.',
        indexed_since: '2026-09-30T08:00:00Z', coverage: { total: 12, selected: 10, failed: 2, unavailable: 0, partial: true, batches: 1 }, missing: [], missing_count: 2 } }));
    assert.match(walkText(partial), /10 de 12 emails sincronizados \(desde 30\/09\/2026\) analisados/);
});
