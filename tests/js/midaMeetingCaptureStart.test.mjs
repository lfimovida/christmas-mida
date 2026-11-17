import assert from 'node:assert/strict';
import { test } from 'node:test';
import { loadPage, renderPage, plain } from './renderPage.mjs';

// Review #79 MEDIUM 2: the worker only starts capture from awaiting_authorization (capture-control.js start()).
// In blocked/stopped the worker has already stopped (blocked also leaves the call), so a button there always failed.
// The page offers the start exactly where the worker accepts it, and explains the other states.
const Show = await loadPage('Mida/Reunioes/Show.jsx');
const DISABLED = /\sdisabled(="[^"]*")?(?=[\s>])/; // the attribute, not Tailwind's disabled: classes
const page = (capture, extra = {}) => {
    const html = renderPage(Show, { auth: { user: { id: 1, name: 'CEO', roles: ['CEO'] } }, workerConfigured: true,
        meeting: { uuid: 'm', title: 'T', status: 'live', is_finished: false, participants: [], capture, ...extra }, events: [] });
    return { html, text: plain(html), start: [...html.matchAll(/<button[^>]*>[^<]*Iniciar captação[^<]*<\/button>/g)].map((m) => m[0]) };
};

test('awaiting_authorization (automatic start off or not yet run): one enabled start button', () => {
    const { start } = page({ state: 'awaiting_authorization' });
    assert.equal(start.length, 1);
    assert.doesNotMatch(start[0], DISABLED);
});

test('awaiting_authorization without a configured worker: the start button is disabled', async () => {
    const html = renderPage(Show, { auth: { user: { id: 1, name: 'CEO', roles: ['CEO'] } }, workerConfigured: false,
        meeting: { uuid: 'm', title: 'T', status: 'live', is_finished: false, participants: [], capture: { state: 'awaiting_authorization' } }, events: [] });
    const start = [...html.matchAll(/<button[^>]*>[^<]*Iniciar captação[^<]*<\/button>/g)].map((m) => m[0]);
    assert.equal(start.length, 1);
    assert.match(start[0], DISABLED);
});

for (const state of ['blocked', 'stopped']) {
    test(`${state}: no button that the worker would refuse, and the page says a new meeting is needed`, () => {
        const { text, start } = page({ state, reason: 'authorization_revoked' });
        assert.equal(start.length, 0);
        assert.ok(!text.includes('Repetir captura'));
        assert.ok(text.includes('não pode ser retomada nesta reunião'), text);
        assert.ok(text.includes('crie uma nova reunião'));
    });
}

test('capturing: no start button', () => {
    assert.equal(page({ state: 'capturing', provider_confirmed: true }).start.length, 0);
});

test('ended meeting: no start button and no recovery message', () => {
    for (const state of ['closed', 'stopped', 'awaiting_authorization']) {
        const { text, start } = page({ state }, { status: 'ended', is_finished: true });
        assert.equal(start.length, 0, state);
        assert.ok(!text.includes('crie uma nova reunião'), state);
    }
});
