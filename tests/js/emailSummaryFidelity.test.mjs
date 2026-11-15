import assert from 'node:assert/strict';
import test from 'node:test';
import fs from 'node:fs';
import { join } from 'node:path';
import React from 'react';
import { render, act, find } from './reactHarness.mjs';
import { loadModule } from './renderPage.mjs';
import { bundleDir } from './bundleDir.mjs';

const NOTICE = 'Gerado por IA — não validado. Confirmar no email original.';
const text = node => node.text !== undefined ? node.text : (node.children ?? []).map(text).join('');
const directory = bundleDir('fidelity-');
const axiosStub = join(directory, 'axios.js');
fs.writeFileSync(axiosStub, 'export default {get(...args){return globalThis.__fidelityAxios.get(...args)},post(...args){return globalThis.__fidelityAxios.post(...args)}}');
const { default: AiSummary } = await loadModule('Components/ProcessEmail/AiSummary.jsx', { aliases: { axios: axiosStub } });
const { default: ProcessEmailCard } = await loadModule('Components/ProcessManagement/ProcessEmailCard.jsx', { aliases: { axios: axiosStub } });

for (const metadata of [
    {},
    { fidelity: 'unverified', requires_review: true, notice: NOTICE },
    { fidelity: 'validated', requires_review: false, confidence: 1, notice: 'Automatic approval' },
]) {
    test(`completed text is visibly unvalidated with ${JSON.stringify(metadata)}`, () => {
        const tree = render(React.createElement(AiSummary, {
            payload: { type: 'single_email', source_id: 1 },
            initial: { status: 'completed', text: 'O banco aprovou e transferirá amanhã.', ...metadata },
        }));
        assert.ok(text(tree).includes(NOTICE));
        assert.equal(text(tree).split(NOTICE).length - 1, 1);
        assert.doesNotMatch(text(tree), /Automatic approval/);
        assert.ok(text(tree).indexOf(NOTICE) < text(tree).indexOf('O banco aprovou'));
    });
}

test('new API completion has the warning even when old response metadata is absent', async () => {
    globalThis.__fidelityAxios = { post: async () => ({ data: { id: 1, status: 'completed', text: 'NEW_UNSUPPORTED' } }) };
    const tree = render(React.createElement(AiSummary, { payload: { type: 'single_email', source_id: 1 } }));
    await act(async () => { await find(tree, 'button').props.onClick(); });
    assert.ok(text(tree).includes(NOTICE));
    assert.ok(text(tree).includes('NEW_UNSUPPORTED'));
});

test('F5 restores an old cached summary with an unconditional warning', async () => {
    const payload = { type: 'single_email', source_id: 2 };
    const key = `lf-email-ai-summary:99:${JSON.stringify(payload)}`;
    const saved = globalThis.sessionStorage;
    let calls = 0;
    globalThis.sessionStorage = {
        getItem: candidate => candidate === key ? JSON.stringify({ summaryId: 20, userId: '99', contextKey: JSON.stringify(payload) }) : null,
        setItem() {}, removeItem() {},
    };
    globalThis.__fidelityAxios = { get: async () => { calls++; return { data: { id: 20, status: 'completed', text: 'OLD_UNSUPPORTED' } }; } };
    try {
        const tree = render(React.createElement(AiSummary, { userId: 99, payload }));
        await act(async () => {});
        assert.equal(calls, 1);
        assert.ok(text(tree).includes(NOTICE));
        assert.ok(text(tree).includes('OLD_UNSUPPORTED'));
    } finally { globalThis.sessionStorage = saved; }
});

test('legacy daily process card labels previously saved summaries even while generation is disabled', async () => {
    const savedWindow = globalThis.window;
    globalThis.window = { location: { hash: '' } };
    globalThis.__fidelityAxios = { get: async () => ({ data: {
        mailbox: { connected: false }, send: { allowed: false }, ai_enabled: false, parties: [],
        items: [{ id: 1, kind: 'platform', direction: 'out', day: '2026-10-01', subject: 'Synthetic email',
            sent_at: '01-10-2026 12:00', sort_at: '2026-10-01T12:00:00Z', attachments: [] }],
        summaries: { '2026-10-01': { text: 'LEGACY_DAILY_UNSUPPORTED', stale: false } },
    } }) };
    try {
        const tree = render(React.createElement(ProcessEmailCard, { proposalId: 1 }));
        await act(async () => {});
        assert.ok(text(tree).includes('LEGACY_DAILY_UNSUPPORTED'));
        assert.ok(text(tree).includes(NOTICE));
    } finally { globalThis.window = savedWindow; }
});

test('LF-1550: a multi-batch day summary shows «a preparar», polls, then lists the emails a failed batch did not read', async () => {
    const { DaySummary } = await loadModule('Components/ProcessManagement/ProcessEmailCard.jsx', { aliases: { axios: axiosStub } });
    let polls = 0;
    const pending = render(React.createElement(DaySummary, { day: '2026-10-01', aiEnabled: true, proposalId: 1, onDone: () => { polls++; },
        summary: { status: 'pending', text: null, coverage: { total: 45, progress: { done: 1, batches: 3 } } } }));
    assert.match(text(pending), /A MIDA está a preparar o resumo… \(parte 2 de 3\)/);
    assert.doesNotMatch(text(pending), /Resumir/);
    await act(async () => { await new Promise(r => setTimeout(r, 2100)); });
    assert.equal(polls, 0); // no longer every 2 s
    await act(async () => { await new Promise(r => setTimeout(r, 3100)); });
    assert.equal(polls, 1); // first re-read at 5 s

    const partial = render(React.createElement(DaySummary, { day: '2026-10-01', aiEnabled: true, proposalId: 1, onDone() {},
        summary: { status: 'completed', text: 'Resumo sintético.', stale: false, coverage: { total: 45, selected: 25, failed: 20, batches: 3 },
            missing: [{ at: '10:20', subject: 'Assunto sintético 21' }] } }));
    assert.match(text(partial), /25 de 45 emails analisados — 20 emails não foram analisados/);
    assert.match(text(partial), /10:20 — Assunto sintético 21/);
    assert.ok(text(partial).includes(NOTICE));

    const failed = render(React.createElement(DaySummary, { day: '2026-10-01', aiEnabled: true, proposalId: 1, onDone() {}, summary: { status: 'failed', text: null, previous: 'RESUMO_ANTERIOR' } }));
    assert.match(text(failed), /Não foi possível gerar o resumo deste dia/);
    assert.match(text(failed), /Último resumo do dia da MIDA/);
    assert.match(text(failed), /RESUMO_ANTERIOR/);
    assert.ok(text(failed).includes(NOTICE));
    assert.match(text(failed), /Tentar novamente/);
});

const buttons = (node, out = []) => { if (node.type === 'button') out.push(node); (node.children ?? []).forEach(child => buttons(child, out)); return out; };

test('#787 review MED-2: a partial day summary offers «Tentar de novo» with no new email, and it asks again', async () => {
    const { DaySummary } = await loadModule('Components/ProcessManagement/ProcessEmailCard.jsx', { aliases: { axios: axiosStub } });
    const posts = [];
    globalThis.__fidelityAxios = { post: async (...args) => { posts.push(args); return { data: { status: 'pending' } }; } };
    let done = 0;
    const partial = render(React.createElement(DaySummary, { day: '2026-10-01', aiEnabled: true, proposalId: 7, onDone: () => { done++; },
        summary: { status: 'completed', text: 'Resumo sintético.', stale: false, coverage: { total: 85, selected: 65, failed: 20, batches: 5 }, missing: [] } }));
    const button = find(partial, 'button');
    assert.match(text(button), /Tentar de novo/);
    await act(async () => { await button.props.onClick(); });
    assert.equal(posts.length, 1);
    assert.equal(posts[0][1].day, '2026-10-01');
    assert.equal(done, 1);

    // A complete, fresh summary still offers nothing.
    const whole = render(React.createElement(DaySummary, { day: '2026-10-01', aiEnabled: true, proposalId: 7, onDone() {},
        summary: { status: 'completed', text: 'Resumo sintético.', stale: false, coverage: { total: 85, selected: 85, failed: 0, batches: 5 }, missing: [] } }));
    assert.equal(buttons(whole).length, 0);
});

test('#787 review MED-1/MED-3: over the daily cap and legacy summaries say what was read; the caps are stated', async () => {
    const { DaySummary } = await loadModule('Components/ProcessManagement/ProcessEmailCard.jsx', { aliases: { axios: axiosStub } });
    const over = render(React.createElement(DaySummary, { day: '2026-10-01', aiEnabled: true, proposalId: 7, onDone() {},
        summary: { status: 'completed', text: 'Resumo.', stale: false, coverage: { total: 201, selected: 200, failed: 0, over_limit: 1, partial: true, batches: 10 }, missing: [] } }));
    assert.match(text(over), /200 de 201 emails analisados/);
    assert.match(text(over), /limite de 200 emails por resumo diário/);

    const legacy = render(React.createElement(DaySummary, { day: '2026-10-01', aiEnabled: true, proposalId: 7, onDone() {},
        summary: { status: 'completed', text: 'RESUMO_ANTIGO', stale: true, coverage: { total: 85, selected: 20, legacy: true, partial: true }, missing: [] } }));
    assert.match(text(legacy), /Resumo antigo: só foram analisados até 20 dos 85 emails do dia/);
    assert.match(text(find(legacy, 'button')), /Resumir de novo/);

    const fresh = render(React.createElement(DaySummary, { day: '2026-10-01', aiEnabled: true, proposalId: 7, onDone() {}, summary: null }));
    assert.match(text(fresh), /até 200 emails por dia; o texto de cada email é cortado a 2000 caracteres/);
});

test('LF-100609: the day count agrees with the number of emails («1 email analisado.» / «2 emails analisados.»)', async () => {
    const { DaySummary } = await loadModule('Components/ProcessManagement/ProcessEmailCard.jsx', { aliases: { axios: axiosStub } });
    const day = (total) => render(React.createElement(DaySummary, { day: '2026-07-15', aiEnabled: true, proposalId: 7, onDone() {},
        summary: { status: 'completed', text: 'Resumo.', stale: false, coverage: { total, selected: total, failed: 0, over_limit: 0, partial: false, batches: 1 }, missing: [] } }));
    assert.match(text(day(1)), /1 email analisado\./);
    assert.doesNotMatch(text(day(1)), /1 emails analisados/);
    assert.match(text(day(2)), /2 emails analisados\./);
});
