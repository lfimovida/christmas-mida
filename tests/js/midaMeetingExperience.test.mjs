import assert from 'node:assert/strict';
import { test } from 'node:test';
import { meetingEvents, meetingSpeakers, minutesWarnings, minutesWithMeetingTitle } from '../../resources/js/lib/midaMeetings.js';
import { loadComponent, loadPage, renderPage, plain } from './renderPage.mjs';

test('profile displays the full database meeting notice without granting a meeting link', async () => {
    const Notifications = await loadPage('Notifications/Index.jsx');
    const html = renderPage(Notifications, {
        auth: { user: { id: 2, name: 'Convidado', roles: ['Consultant'] } },
        notifications: { data: [{ id: 'notice', read_at: null, created_at: '2026-10-20T12:00:00Z',
            data: { type: 'mida_meeting_information', message: 'O áudio será processado para criar uma transcrição e uma ata. Os resultados terão acessos restritos.' } }] },
    });
    assert.match(plain(html), /Informação sobre reunião com a MIDA/);
    assert.match(plain(html), /O áudio será processado para criar uma transcrição e uma ata/);
    assert.match(plain(html), /Os resultados terão acessos restritos/);
    assert.doesNotMatch(html, /href="[^"]*mida-meetings.show/);
});

test('meeting invitation renders an unchecked required declaration and explicit invitee notice', async () => {
    const Index = await loadPage('Mida/Reunioes/Index.jsx');
    const html = renderPage(Index, {
        auth: { user: { id: 1, name: 'CEO', roles: ['CEO'] } }, workerConfigured: true,
        informationNotice: { version: 'test-version', text: 'Declaração de informação previamente aprovada.' },
        authorityNotice: { version: 'authority-version', text: 'Declaração de responsabilidade do organizador.' },
    });
    const declarations = html.match(/<input[^>]*type="checkbox"[^>]*required=""[^>]*>/g) || [];
    assert.equal(declarations.length, 2, 'as duas declarações têm de ser obrigatórias');
    for (const declaration of declarations) assert.doesNotMatch(declaration, /checked/);
    assert.ok(declarations.some((d) => /name="authority_confirmed"/.test(d)), 'a declaração de autoridade do organizador é obrigatória');
    assert.match(plain(html), /Declaração de informação previamente aprovada/);
    assert.match(plain(html), /Declaração de responsabilidade do organizador/);
    assert.match(plain(html), /não constituem consentimento individual/);
    assert.match(plain(html), /não é importada do Zoom/);
});

test('meeting detail distinguishes delivered information from capture authority and prepares external notice', async () => {
    const Show = await loadPage('Mida/Reunioes/Show.jsx');
    const html = renderPage(Show, {
        auth: { user: { id: 1, name: 'CEO', roles: ['CEO'] } }, workerConfigured: true,
        meeting: { uuid: 'meeting-test', title: 'Teste', status: 'joining', is_finished: false,
            information: { ready: false, confirmed_at: '2026-10-20T12:00:00Z', sent_count: 1, internal_count: 1,
                external: ['convidado@example.test'], external_notice: 'Aviso externo a comunicar antes da reunião.' } },
        events: [],
    });
    assert.match(plain(html), /Avisos no perfil: 1\/1/);
    assert.match(plain(html), /convidado@example.test/);
    assert.match(html, /Aviso externo a comunicar antes da reunião/);
    assert.match(plain(html), /não autoriza/);
});

test('speech (including what Mida said) is the transcript; every worker decision, state and error is diagnostics', () => {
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
    assert.deepEqual(grouped.transcript.map(e => e.id), [4, 5]);
    assert.deepEqual(grouped.diagnostics.map(e => e.id), [1, 2, 3, 6, 7]);
    assert.equal(grouped.interventions, undefined);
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
    assert.match(warnings[0], /cita falas da transcrição em vez de as resumir/);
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

test('the worker\'s generic minutes title gives way to the meeting title (LF-100505 demo)', () => {
    const generic = '# Ata — Reunião — ata para revisão\n\nReunião: X\n\n## Resumo\nTexto.';
    assert.equal(minutesWithMeetingTitle(generic, 'Reunião de equipa').split('\n')[0], '# Ata — Reunião de equipa');
    assert.match(minutesWithMeetingTitle(generic, 'Equipa'), /## Resumo\nTexto\./);
    // Sem título, ou outra ata: fica como veio.
    assert.equal(minutesWithMeetingTitle(generic, ''), generic);
    assert.equal(minutesWithMeetingTitle('# Ata — Direção\n\nTexto', 'Equipa'), '# Ata — Direção\n\nTexto');
    // Um título com quebra de linha não abre um bloco novo no markdown.
    assert.equal(minutesWithMeetingTitle(generic, 'Linha 1\n## Injetado').split('\n')[0], '# Ata — Linha 1 ## Injetado');
});
