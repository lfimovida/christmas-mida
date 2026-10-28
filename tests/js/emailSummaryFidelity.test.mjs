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
