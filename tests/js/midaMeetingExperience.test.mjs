import assert from 'node:assert/strict';
import { test } from 'node:test';
import { meetingEvents, meetingSpeakers, minutesWarnings } from '../../resources/js/lib/midaMeetings.js';
import { loadComponent, loadPage, renderPage, plain } from './renderPage.mjs';

test('meeting diagnostics never become business decisions and historical events remain intact', () => {
    const events = [
        { id: 1, kind: 'decision', text: '[addressed] addressed: wake word' },
        { id: 2, kind: 'decision', text: '[answer] answer: LLM 147 ms' },
        { id: 3, kind: 'decision', text: '[chat-fallback] no avatar' },
        { id: 4, kind: 'mida_said', text: 'Sugiro rever a documentação.' },
        { id: 5, kind: 'transcript', speaker: 'Ana', text: 'Aprovámos o prazo.' },
        { id: 6, kind: 'decision', text: 'Prazo aprovado para sexta-feira.' },
        { id: 7, kind: 'error', text: 'Falha temporária' },
    ];
    const original = structuredClone(events);
    const grouped = meetingEvents(events);
    assert.deepEqual(grouped.transcript.map(e => e.id), [5]);
    assert.deepEqual(grouped.interventions.map(e => e.id), [4, 6]);
    assert.deepEqual(grouped.diagnostics.map(e => e.id), [1, 2, 3, 7]);
    assert.deepEqual(events, original);
});

test('speaker labels are Unicode-preserving and do not infer an identity from a transcript', () => {
    assert.deepEqual(meetingSpeakers(['Ana São João'], [
        { kind: 'transcript', speaker: 'Ana São João' },
        { kind: 'transcript', speaker: 'Participante sintético' },
        { kind: 'transcript', speaker: 'Participante' },
        { kind: 'transcript', speaker: null },
        { kind: 'mida_said', speaker: 'Mida' },
    ]), { identified: ['Ana São João'], unassociated: ['Participante sintético'], unknown: true });
    assert.deepEqual(meetingSpeakers([], [{ kind: 'transcript', speaker: 'Bruno' }]), { identified: [], unassociated: ['Bruno'], unknown: false });
});

test('synthetic content defects are reported without rewriting the received summary or decisions', () => {
    const text = '## Participantes\n- (nenhuma)\n\n## Resumo\n[00:00] Ana: texto. [00:01] Mida: resposta.\n\n## Decisões\n- [00:01] Mida: resposta.\n';
    const warnings = minutesWarnings(text, ['Ana']);
    assert.equal(warnings.length, 3);
    assert.match(warnings[0], /reproduz intervenções/);
    assert.deepEqual(minutesWarnings('## Resumo\nAssuntos organizados.\n\n## Decisões\n- Rever o plano.'), []);
    assert.match(text, /Mida: resposta/);
});

test('minutes render headings, lists and tables without executing HTML or loading images', async () => {
    const Minutes = await loadComponent('Components/Mida/MeetingMinutes.jsx');
    const html = renderPage(Minutes, { text: '# Ata — São João\n\n## Decisões\n- Ação aprovada\n\n| Responsável | Prazo |\n|---|---|\n| Por definir | Por definir |\n\n<script>alert(1)</script>\n![tracking](https://outside.invalid/x)\n[unsafe](javascript:alert(1))' });
    assert.match(html, /<h3[^>]*>Ata — São João<\/h3>/);
    assert.match(html, /<ul/);
    assert.match(html, /<table/);
    assert.match(plain(html), /Ação aprovada/);
    assert.doesNotMatch(html, /<script|<img|href="javascript:/);
});

test('meeting detail separates source participants, unassociated speakers, diagnostics and PDF downloads', async () => {
    const Show = await loadPage('Mida/Reunioes/Show.jsx');
    const html = renderPage(Show, { auth: { user: { id: 1, name: 'CEO', roles: ['CEO'] } }, workerConfigured: true,
        meeting: { uuid: 'meeting-test', title: 'Teste', status: 'live', is_finished: false, participants: [], artifacts: { minutes: true, transcript: true, recording: true }, minutes: '# Ata\n\n## Resumo\nTema preservado.' },
        events: [{ id: 1, kind: 'transcript', speaker: 'Ana', text: 'Ação válida' }, { id: 2, kind: 'decision', text: '[answer] LLM 147 ms' }],
    });
    assert.match(plain(html), /Oradores ainda não associados Ana/);
    assert.match(html, /Diagnóstico técnico \(1\)/);
    assert.match(html, /Descarregar ata \(PDF\)/);
    assert.match(html, /\?pdf=1/);
    assert.doesNotMatch(html, /<pre[^>]*>.*# Ata/);
});
