// LF-100740 — numa reunião terminada (`ended`) ou falhada (`failed`) os comandos ao vivo
// desaparecem; detalhes, ata, transcrição e consumos ficam. «Parar captação» só fica se a
// captação ainda se der como ativa (o servidor aceita parar depois do fim, de propósito).
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { meetingControls } from '../../resources/js/lib/midaMeetings.js';
import { loadPage, renderPage, plain } from './renderPage.mjs';

const LIVE_LABELS = ['Parar captação', 'Tirar da reunião', 'Silenciar', 'Sugestões:', 'Dizer', 'Simular'];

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
    for (const label of LIVE_LABELS) assert.ok(hasButton(html, label), `falta «${label}» numa reunião ativa`);
    assert.match(html, /placeholder="Texto que a Mida diz na reunião"/);
    assert.doesNotMatch(plain(html), /os comandos ao vivo já não estão disponíveis/);
});

for (const [status, phrase] of [['ended', 'A reunião terminou'], ['failed', 'A reunião falhou']]) {
    test(`a ${status} meeting hides the live controls and keeps the details`, async () => {
        const html = await render({ status, status_label: status === 'ended' ? 'Terminada' : 'Falhou', is_finished: true,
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
    });
}

test('a finished meeting whose capture still reports active keeps only «Parar captação»', async () => {
    const html = await render({ status: 'ended', is_finished: true, capture: { state: 'capturing', provider_confirmed: true } });
    assert.ok(hasButton(html, 'Parar captação'));
    for (const label of LIVE_LABELS.filter((l) => l !== 'Parar captação')) assert.ok(!hasButton(html, label), `«${label}» ainda aparece`);
    assert.match(plain(html), /A captação ainda se dá como ativa/);
});

test('meetingControls: live before the end, stop-only after it while capture runs', () => {
    for (const status of ['scheduled', 'joining', 'live']) {
        assert.deepEqual(meetingControls({ status, is_finished: false, capture: { state: 'capturing' } }), { live: true, stopCaptureAfterEnd: false });
    }
    for (const state of ['capturing', 'starting', 'stopping']) {
        assert.deepEqual(meetingControls({ status: 'failed', is_finished: true, capture: { state } }), { live: false, stopCaptureAfterEnd: true });
    }
    for (const state of ['stopped', 'closed', 'blocked', 'awaiting_authorization', undefined]) {
        assert.deepEqual(meetingControls({ status: 'ended', is_finished: true, capture: state ? { state } : undefined }), { live: false, stopCaptureAfterEnd: false });
    }
    assert.deepEqual(meetingControls(null), { live: true, stopCaptureAfterEnd: false });
});
