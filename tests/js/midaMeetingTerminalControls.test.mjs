// LF-100740 — numa reunião terminada (`ended`) ou falhada (`failed`) os comandos ao vivo
// desaparecem; detalhes, ata, transcrição e consumos ficam. «Parar captação» só fica se a
// captação ainda se der como ativa (o servidor aceita parar depois do fim, de propósito).
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { SLOW_POLL_MS, meetingControls, pollInterval } from '../../resources/js/lib/midaMeetings.js';
import { loadPage, renderPage, plain } from './renderPage.mjs';

const LIVE_LABELS = ['Parar captação', 'Tirar da reunião', 'Silenciar', 'Ativar som', 'Sugestões:', 'Dizer', 'Simular', 'Iniciar captação'];

const render = async (meeting) => {
    const Show = await loadPage('Mida/Reunioes/Show.jsx');
    return renderPage(Show, {
        auth: { user: { id: 1, name: 'CEO', roles: ['CEO'] } }, workerConfigured: true,
        meeting: { uuid: 'm', title: 'Reunião de teste', participants: [], ...meeting },
        events: [{ id: 1, kind: 'transcript', speaker: 'Ana', text: 'FALA-DA-REUNIAO', at: '2026-11-11T10:00:00Z' }],
    });
};

const buttons = (html) => [...html.matchAll(/<button[^>]*>([\s\S]*?)<\/button>/g)].map((m) => plain(m[1]).trim());
const hasButton = (html, label) => buttons(html).some((b) => b.startsWith(label));

test('a live meeting shows every live control', async () => {
    const html = await render({ status: 'live', is_finished: false, capture: { state: 'capturing', provider_confirmed: true } });
    for (const label of ['Parar captação', 'Tirar da reunião', 'Silenciar', 'Sugestões:', 'Dizer', 'Simular']) assert.ok(hasButton(html, label), `falta «${label}» numa reunião ativa`);
    const muted = await render({ status: 'live', is_finished: false, muted: true, capture: { state: 'awaiting_authorization' } });
    assert.ok(hasButton(muted, 'Ativar som') && hasButton(muted, 'Iniciar captação'), 'a variante silenciada e o início da captação existem antes do fim');
    assert.match(html, /placeholder="Texto que a Mida diz na reunião"/);
    assert.doesNotMatch(plain(html), /os comandos ao vivo já não estão disponíveis/);
});

for (const [status, phrase] of [['ended', 'A reunião terminou'], ['failed', 'A reunião falhou']]) {
    test(`a ${status} meeting hides the live controls and keeps the details`, async () => {
        const html = await render({ status, status_label: status === 'ended' ? 'Terminada' : 'Falhou', is_finished: true, muted: true,
            failure_reason: 'MOTIVO-DA-FALHA', minutes_retry_available: true,
            capture: { state: 'stopped', provider_confirmed: false }, minutes: '# Ata\n\n## Resumo\nRESUMO-DA-ATA', has_minutes: true });
        for (const label of LIVE_LABELS) assert.ok(!hasButton(html, label), `«${label}» ainda aparece numa reunião ${status}`);
        assert.doesNotMatch(html, /placeholder="Texto que a Mida diz na reunião"/);
        assert.doesNotMatch(html, /placeholder="Pergunta simulada/);
        assert.doesNotMatch(html, /aria-label="Controlo de captação"/);
        const text = plain(html);
        assert.match(text, new RegExp(`${phrase}: os comandos ao vivo já não estão disponíveis`));
        // Details stay: title, the three tabs, the minutes and the transcript.
        assert.match(text, /Reunião de teste/);
        assert.equal([...html.matchAll(/role="tab"/g)].length, 3);
        assert.match(text, /RESUMO-DA-ATA/);
        assert.match(text, /FALA-DA-REUNIAO/);
        // Outside the live controls: the minutes retry stays, and so does the failure reason.
        assert.ok(hasButton(html, 'Tentar gerar novamente'), 'o «Tentar gerar novamente» da ata tem de ficar');
        if (status === 'failed') assert.match(text, /Porque falhou: MOTIVO-DA-FALHA/);
    });
}

test('a finished meeting whose capture still reports active keeps only «Parar captação»', async () => {
    const html = await render({ status: 'ended', is_finished: true, capture: { state: 'capturing', provider_confirmed: true } });
    assert.ok(hasButton(html, 'Parar captação'));
    for (const label of LIVE_LABELS.filter((l) => l !== 'Parar captação')) assert.ok(!hasButton(html, label), `«${label}» ainda aparece`);
    assert.match(plain(html), /A captação pode ainda não ter parado/);
});

test('meetingControls: live before the end, stop-only after it while capture runs', () => {
    for (const status of ['scheduled', 'joining', 'live']) {
        assert.deepEqual(meetingControls({ status, is_finished: false, capture: { state: 'capturing' } }), { live: true, stopCaptureAfterEnd: false, stopCaptureUnreachable: false });
    }
    for (const state of ['capturing', 'starting', 'stopping']) {
        assert.deepEqual(meetingControls({ status: 'failed', is_finished: true, capture: { state } }), { live: false, stopCaptureAfterEnd: true, stopCaptureUnreachable: false });
    }
    // Worker blocks where the recording may still run: the stop stays (the worker's stop() asks the provider again).
    for (const reason of ['provider_stop_unconfirmed', 'capture_start_unconfirmed', 'unexpected_provider_capture']) {
        assert.deepEqual(meetingControls({ status: 'ended', is_finished: true, capture: { state: 'blocked', reason } }), { live: false, stopCaptureAfterEnd: true, stopCaptureUnreachable: false }, reason);
    }
    // The server's defaults (no capture event ever) and the settled states: no button.
    assert.equal(meetingControls({ is_finished: true, capture: { state: 'blocked', reason: 'stored_capture_unavailable' } }).stopCaptureAfterEnd, true,
        'estado guardado ilegível: na dúvida, o botão fica');
    for (const capture of [{ state: 'blocked', reason: 'capture_not_verified' },
        { state: 'blocked' }, { state: 'stopped' }, { state: 'closed' }, { state: 'awaiting_authorization' }, undefined]) {
        assert.deepEqual(meetingControls({ status: 'ended', is_finished: true, capture }), { live: false, stopCaptureAfterEnd: false, stopCaptureUnreachable: false }, JSON.stringify(capture));
    }
    assert.deepEqual(meetingControls(null), { live: true, stopCaptureAfterEnd: false, stopCaptureUnreachable: false });
});

test('after the end the page polls only while the capture can still change', () => {
    const base = { status: 'failed', is_finished: true, has_minutes: true };
    for (const state of ['capturing', 'starting', 'stopping']) assert.equal(pollInterval({ ...base, capture: { state } }), SLOW_POLL_MS, state);
    // `blocked` never leaves `blocked`: polling would never end.
    assert.equal(pollInterval({ ...base, capture: { state: 'blocked', reason: 'provider_stop_unconfirmed' } }), null);
    assert.equal(pollInterval({ ...base, capture: { state: 'stopped' } }), null);
    assert.equal(pollInterval({ ...base, capture: { state: 'blocked', reason: 'capture_not_verified' } }), null);
});

// Source guards (SSR does not run effects or click handlers): brittle on purpose, one line each.
test('the stop after the end only hides on a real success, and polling re-arms on capture changes', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/Mida/Reunioes/Show.jsx', import.meta.url), 'utf8');
    assert.match(src, /onSuccess: \(page\) => onDone && onDone\(page\)/, 'act passes the visited page to onDone');
    assert.match(src, /if \(!page\?\.props\?\.flash\?\.error\) setStopRequestedAfterEnd\(true\)/, 'a worker error (flash.error redirect) must keep the button');
    assert.match(src, /meeting\?\.capture\?\.state, meeting\?\.capture\?\.reason/, 'the polling effect depends on the capture state');
});

// LF-100740 L1: released by the worker, the server refuses the stop. The button goes; a warning
// replaces it only when the capture may still be running. Purged data alone does not remove the stop:
// the worker may still hold the meeting.
const UNREACHABLE = /Não é possível interromper a captação nesta página/;

test('meetingControls: the emergency stop stays while the worker still holds the meeting (purged or not), a warning replaces it after release', () => {
    const blocked = { state: 'blocked', reason: 'provider_stop_unconfirmed' };
    for (const capture of [blocked, { state: 'capturing' }]) {
        assert.deepEqual(meetingControls({ status: 'ended', is_finished: true, worker_released: false, capture }),
            { live: false, stopCaptureAfterEnd: true, stopCaptureUnreachable: false }, 'worker present');
        assert.deepEqual(meetingControls({ status: 'failed', is_finished: true, worker_released: true, capture }),
            { live: false, stopCaptureAfterEnd: false, stopCaptureUnreachable: true }, 'worker released');
        assert.deepEqual(meetingControls({ status: 'ended', is_finished: true, worker_released: false, transcript_purged_at: '2026-11-01T00:00:00Z', capture }),
            { live: false, stopCaptureAfterEnd: true, stopCaptureUnreachable: false }, 'data purged, worker present: the stop stays');
        assert.deepEqual(meetingControls({ status: 'ended', is_finished: true, worker_released: true, transcript_purged_at: '2026-11-01T00:00:00Z', capture }),
            { live: false, stopCaptureAfterEnd: false, stopCaptureUnreachable: true }, 'data purged and worker released');
    }
    // No concrete reason to suspect a running capture: no warning, released or not.
    for (const capture of [{ state: 'stopped' }, { state: 'closed' }, { state: 'blocked', reason: 'capture_not_verified' }, undefined]) {
        assert.deepEqual(meetingControls({ status: 'ended', is_finished: true, worker_released: true, transcript_purged_at: '2026-11-01T00:00:00Z', capture }),
            { live: false, stopCaptureAfterEnd: false, stopCaptureUnreachable: false }, JSON.stringify(capture));
    }
    // A live meeting is never affected by these flags.
    assert.deepEqual(meetingControls({ status: 'live', is_finished: false, worker_released: true, capture: { state: 'capturing' } }),
        { live: true, stopCaptureAfterEnd: false, stopCaptureUnreachable: false });
});

test('a released meeting with a blocked capture shows the warning instead of «Parar captação»; a present worker keeps the button', async () => {
    const capture = { state: 'blocked', reason: 'provider_stop_unconfirmed' };
    const released = await render({ status: 'ended', is_finished: true, worker_released: true, capture });
    assert.ok(!hasButton(released, 'Parar captação'));
    assert.match(plain(released), UNREACHABLE);
    const present = await render({ status: 'ended', is_finished: true, worker_released: false, capture });
    assert.ok(hasButton(present, 'Parar captação'));
    assert.doesNotMatch(plain(present), UNREACHABLE);
    const purged = await render({ status: 'ended', is_finished: true, worker_released: false, transcript_purged_at: '2026-11-01T00:00:00Z', capture });
    assert.ok(hasButton(purged, 'Parar captação'), 'purged data with the worker present keeps the emergency stop');
    assert.doesNotMatch(plain(purged), UNREACHABLE);
    const settled = await render({ status: 'failed', is_finished: true, worker_released: true, capture: { state: 'stopped' } });
    assert.doesNotMatch(plain(settled), UNREACHABLE, 'no warning without a reason to suspect a running capture');
});

test('after release or purge the page stops polling a capture that can no longer change', () => {
    const base = { status: 'ended', is_finished: true, has_minutes: true, capture: { state: 'capturing' } };
    assert.equal(pollInterval(base), SLOW_POLL_MS);
    assert.equal(pollInterval({ ...base, worker_released: true }), null);
    assert.equal(pollInterval({ ...base, transcript_purged_at: '2026-11-01T00:00:00Z' }), null);
});
