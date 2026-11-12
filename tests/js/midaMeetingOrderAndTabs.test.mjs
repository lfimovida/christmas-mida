import assert from 'node:assert/strict';
import { test } from 'node:test';
import * as lib from '../../resources/js/lib/midaMeetings.js';
import { loadPage, renderPage, plain } from './renderPage.mjs';

const { meetingEvents, mergeEvents } = lib;
const ev = (id, at, kind = 'transcript', text = `e${id}`) => ({ id, at, kind, speaker: 'Ana', text });

test('transcript is presented in real chronological order even when recovered events have higher ids', () => {
    // Mida answered at 10:01 (id 1); the question was recovered later from the final transcript (id 2) at 10:00.
    const grouped = meetingEvents([ev(1, '2026-11-05T10:01:00+00:00', 'mida_said', 'resposta'), ev(2, '2026-11-05T10:00:00+00:00', 'transcript', 'pergunta')]);
    assert.deepEqual(grouped.transcript.map((e) => e.id), [2, 1]);
});

test('ties are broken by id, timezone offsets are compared as instants, and an unparsable time keeps its id position', () => {
    const grouped = meetingEvents([
        ev(5, '2026-11-05T10:00:00+00:00'), ev(3, '2026-11-05T10:00:00+00:00'),
        ev(4, '2026-11-05T10:30:00+01:00'),              // 09:30Z: before the 10:00Z events
        ev(6, 'not a date'), ev(7, '2026-11-05T11:00:00+00:00'),
    ]);
    assert.deepEqual(grouped.transcript.map((e) => e.id), [4, 3, 5, 6, 7]);
});

test('ordering is presentation only: the input is untouched and merging stays keyed by id (dedup and pagination)', () => {
    const events = [ev(1, '2026-11-05T10:01:00+00:00'), ev(2, '2026-11-05T10:00:00+00:00')];
    const copy = structuredClone(events);
    meetingEvents(events);
    assert.deepEqual(events, copy);
    assert.deepEqual(mergeEvents(events, [ev(3, '2026-11-05T09:00:00+00:00'), ev(2, '2026-11-05T10:00:00+00:00')]).map((e) => e.id), [1, 2, 3]);
});

test('the page lists a recovered question before Mida\'s later answer', async () => {
    const Show = await loadPage('Mida/Reunioes/Show.jsx');
    const html = renderPage(Show, { auth: { user: { id: 1, name: 'CEO', roles: ['CEO'] } }, workerConfigured: true,
        meeting: { uuid: 'm', title: 'T', status: 'ended', is_finished: true, participants: [], capture: { state: 'stopped' } },
        events: [ev(1, '2026-11-05T10:01:00+00:00', 'mida_said', 'RESPOSTA-DA-MIDA'), ev(2, '2026-11-05T10:00:00+00:00', 'transcript', 'PERGUNTA-RECUPERADA')] });
    const text = plain(html);
    assert.ok(text.indexOf('PERGUNTA-RECUPERADA') > -1 && text.indexOf('PERGUNTA-RECUPERADA') < text.indexOf('RESPOSTA-DA-MIDA'));
});

test('nextTab implements the ARIA tabs keyboard model with wrap-around', () => {
    const tabs = ['ata', 'transcricao', 'consumos'];
    assert.equal(lib.nextTab(tabs, 'ata', 'ArrowRight'), 'transcricao');
    assert.equal(lib.nextTab(tabs, 'consumos', 'ArrowRight'), 'ata');
    assert.equal(lib.nextTab(tabs, 'ata', 'ArrowLeft'), 'consumos');
    assert.equal(lib.nextTab(tabs, 'transcricao', 'Home'), 'ata');
    assert.equal(lib.nextTab(tabs, 'ata', 'End'), 'consumos');
    for (const key of ['Enter', ' ', 'Tab', 'a', 'ArrowDown']) assert.equal(lib.nextTab(tabs, 'ata', key), null);
    assert.equal(lib.nextTab(tabs, 'inexistente', 'ArrowRight'), null);
});

test('tabs expose the ARIA pattern: tab/tabpanel association, roving tabindex, one selected', async () => {
    const Show = await loadPage('Mida/Reunioes/Show.jsx');
    const html = renderPage(Show, { auth: { user: { id: 1, name: 'CEO', roles: ['CEO'] } }, workerConfigured: true,
        meeting: { uuid: 'm', title: 'T', status: 'ended', is_finished: true, participants: [], capture: { state: 'stopped' }, minutes: '# Ata\n\n## Resumo\nOk.', has_minutes: true }, events: [] });
    const tabs = [...html.matchAll(/<button[^>]*role="tab"[^>]*>/g)].map((m) => m[0]);
    assert.equal(tabs.length, 3);
    const attr = (tag, name) => new RegExp(`${name}="([^"]*)"`).exec(tag)?.[1];
    const panels = [...html.matchAll(/<div[^>]*role="tabpanel"[^>]*>/g)].map((m) => m[0]);
    assert.equal(panels.length, 3, 'um painel por separador');
    for (const tag of tabs) {
        assert.ok(attr(tag, 'id'), 'o separador tem id');
        const panel = panels.find((p) => attr(p, 'id') === attr(tag, 'aria-controls'));
        assert.ok(panel, 'aria-controls aponta para um painel existente');
        assert.equal(attr(panel, 'aria-labelledby'), attr(tag, 'id'));
        assert.equal(attr(tag, 'tabindex'), attr(tag, 'aria-selected') === 'true' ? '0' : '-1');
    }
    assert.equal(tabs.filter((t) => attr(t, 'aria-selected') === 'true').length, 1);
    assert.equal(panels.filter((p) => !/\bhidden(=|\s|>)/.test(p)).length, 1, 'só o painel selecionado está visível');
});
