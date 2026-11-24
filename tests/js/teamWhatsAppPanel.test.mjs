// LF-100389 (fase 1) — painel «WhatsApp <equipa>» na apólice e no processo de
// imobiliário. O servidor decide quem vê e quem escreve; o componente desenha o
// que recebeu. Aqui prova-se: os dois sentidos, o selo «Simulação — não
// enviado» em cada mensagem e o aviso geral, a caixa de escrita só com
// can_write, o simulador de recebidas só com can_simulate_inbound, e nada sem
// painel (flag desligada).
//
// Correr: `node tests/js/teamWhatsAppPanel.test.mjs`.
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { loadModule, renderPage } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const Panel = (await loadModule('Components/TeamWhatsApp/TeamWhatsAppPanel.jsx')).default;
const { defaultTemplateKey } = await loadModule('lib/whatsappPanel.js');

const panel = {
    team: 'imobiliario', team_label: 'Imobiliário', team_phone: '+351910000001', team_active: true,
    client_name: 'Maria Proprietária', client_role: 'Proprietário', client_phone: '+351912345678',
    phone_usable: true, consent: { ok: false, label: 'RGPD do proprietário por assinar · consentimento WhatsApp por registar' },
    can_write: true, can_simulate_inbound: true, simulation: true, max_body: 2000,
    messages: [
        { id: 1, direction: 'outbound', body: 'Visita quinta às 15h?', status: 'simulated', status_label: 'Simulação — não enviado', author: 'Ana Consultora', at_formatted: '11/11/2026 10:00' },
        { id: 2, direction: 'inbound', body: 'Quinta está ótimo.', status: 'simulated', status_label: 'Simulação — recebida', author: 'Maria Proprietária', at_formatted: '11/11/2026 10:05' },
    ],
    routes: { send: '/whatsapp-equipas/imobiliario/5/mensagens', simulate_inbound: '/whatsapp-equipas/imobiliario/5/simular-recebida' },
};

test('sem painel (flag desligada) não desenha nada', () => {
    assert.strictEqual(renderPage(Panel, { panel: null, userId: 1 }).replace(/<!--.*?-->/g, '').trim(), '');
});

test('os dois sentidos, cada um com «Simulação — não enviado», e o aviso geral', () => {
    const html = renderPage(Panel, { panel, userId: 1 });
    assert.ok(html.includes('WhatsApp <!-- -->Imobiliário') || html.includes('WhatsApp Imobiliário'), html);
    assert.ok(/Número da equipa: (<!-- -->)?\+351910000001/.test(html), html);
    assert.ok(html.includes('+351910000001'), html);
    assert.ok(html.includes('data-direction="outbound"') && html.includes('data-direction="inbound"'), html);
    assert.ok(html.includes('Simulação — recebida'), html);
    assert.ok((html.match(/Simulação — não enviado/g) || []).length >= 1, html);
    assert.ok(html.includes('Modo de simulação.'), html);
    assert.ok(html.includes('As mensagens da equipa não são enviadas ao cliente'), html);
    // Without automatic sends, no word about them.
    assert.ok(!html.includes('Os envios automáticos'), html);
    assert.ok(html.includes('Visita quinta às 15h?') && html.includes('Quinta está ótimo.'), html);
});

test('caixa de escrita só com can_write; simulador só com can_simulate_inbound', () => {
    const full = renderPage(Panel, { panel, userId: 1 });
    assert.ok(full.includes('Mensagem para o cliente'), full);
    assert.ok(full.includes('Simular mensagem do cliente (só DEV)'), full);

    const readOnly = renderPage(Panel, { panel: { ...panel, can_write: false, can_simulate_inbound: false, write_blocked_label: 'Só leitura: pode ler a conversa, mas não escrever ao cliente.' }, userId: 1 });
    assert.ok(!readOnly.includes('Mensagem para o cliente'), readOnly);
    assert.ok(!readOnly.includes('Simular mensagem do cliente'), readOnly);
    // UX U3: the read-only line comes first, before the simulation note and the conversation.
    const line = readOnly.indexOf('Só leitura: pode ler a conversa');
    assert.ok(line > -1 && line < readOnly.indexOf('Modo de simulação') && line < readOnly.indexOf('Visita quinta'), readOnly);
    assert.ok(/role="status"[^>]*data-testid="team-whatsapp-read-only"/.test(readOnly), readOnly);
});

test('sem número utilizável avisa; sem número da equipa diz que está por definir', () => {
    const html = renderPage(Panel, { panel: { ...panel, phone_usable: false, client_phone: null, team_phone: null }, userId: 1 });
    assert.ok(html.includes('Sem número de telemóvel válido registado'), html);
    assert.ok(/Número da equipa: (<!-- -->)?por definir/.test(html), html);
});

test('número da equipa inativo nas Definições: o painel diz «inativo»; ativo ou por definir, não', () => {
    const off = renderPage(Panel, { panel: { ...panel, team_active: false }, userId: 1 });
    assert.ok(/\+351910000001(<!-- -->)?<span[^>]*> · inativo<\/span>/.test(off), off);
    const on = renderPage(Panel, { panel, userId: 1 });
    assert.ok(!on.includes('inativo'), on);
    const none = renderPage(Panel, { panel: { ...panel, team_phone: null, team_active: false }, userId: 1 });
    assert.ok(!none.includes('inativo') && /por definir/.test(none), none);
});

test('conversa longa começa recolhida (como o crédito, > 10)', () => {
    const many = Array.from({ length: 11 }, (_, i) => ({ ...panel.messages[0], id: i + 1, body: `m${i}` }));
    const html = renderPage(Panel, { panel: { ...panel, messages: many }, userId: 1 });
    assert.ok(html.includes('Mostrar conversa (<!-- -->11<!-- -->)') || html.includes('Mostrar conversa (11)'), html);
    assert.ok(!html.includes('data-testid="team-whatsapp-messages"'), html);
});

// ---------------------------------------------------------------- LF-1772

const comms = {
    ...panel,
    timeline: [
        { key: 'wa-2', channel: 'whatsapp', direction: 'inbound', author: 'Maria Proprietária', body: 'Quinta está ótimo.', status_label: 'Simulação — recebida', at_formatted: '11/11/2026 10:05' },
        { key: 'email-7', channel: 'email', direction: 'outbound', author: 'Envio automático', body: 'Assunto: Lembrete', status_label: 'Lembrete automático', at_formatted: '10/11/2026 12:00' },
    ],
    window: { open: true, until: '2026-11-12T10:05:00+00:00', until_formatted: '12/11/2026 10:05' },
    templates: [
        { key: 'cpcv_assinado', label: 'Falta o CPCV assinado', from_email: 'CPCV assinado', text: 'Olá Maria! Falta o CPCV. Ana, Grupo L&F', meta_approved: false },
    ],
};

test('LF-1772: «Comunicações» mostra a linha do tempo do servidor, pela ordem dada, com o canal de cada item', () => {
    const html = renderPage(Panel, { panel: comms, userId: 1 });
    assert.ok(html.includes('>Comunicações</h2>'), html);
    assert.ok(html.includes('data-testid="team-communications-timeline"'), html);
    const wa = html.indexOf('Quinta está ótimo.');
    const mail = html.indexOf('Assunto: Lembrete');
    assert.ok(wa > -1 && mail > wa, 'newest first, as the server sorted it');
    assert.ok(html.includes('data-channel="email"') && html.includes('data-channel="whatsapp"'), html);
    for (const chip of ['Tudo', 'WhatsApp', 'Email']) assert.ok(html.includes(`>${chip}</button>`), chip);
    assert.ok(html.includes('aria-pressed="true"'), html);
});

test('LF-1772: janela aberta = texto livre permitido e o modelo é opcional', () => {
    const html = renderPage(Panel, { panel: comms, userId: 1 });
    assert.ok(/data-open="true"/.test(html) && /12\/11\/2026 10:05/.test(html), html);
    assert.ok(html.includes('Sem modelo (texto livre)'), html);
    assert.ok(!/<option value=""[^>]*disabled/.test(html), html);
    assert.ok(!/<textarea[^>]*readonly/i.test(html), html);
    assert.ok(html.includes('por aprovar na Meta'), html);
});

test('LF-1772: janela fechada = só modelo; o texto do modelo aparece e não se edita', () => {
    const html = renderPage(Panel, { panel: { ...comms, window: { open: false, until: null, until_formatted: null } }, userId: 1 });
    assert.ok(/data-open="false"/.test(html) && html.includes('só pode enviar um modelo'), html);
    assert.ok(/<option value=""[^>]*disabled/.test(html), html);
    // #1240 validation: the chosen template shows its whole text (not a scrolling
    // read-only box), says it cannot be edited, and there is no free-text box.
    assert.ok(/data-testid="team-whatsapp-template-text"[^>]*>Olá Maria! Falta o CPCV\. Ana, Grupo L&amp;F</.test(html), html);
    assert.ok(html.includes('O texto do modelo não se altera'), html);
    assert.ok(!/<textarea/.test(html), html);
});

test('#1240: a escolha do modelo acompanha a janela (aberta = texto livre; fechada = primeiro modelo)', () => {
    assert.strictEqual(defaultTemplateKey(true, comms.templates), '');
    assert.strictEqual(defaultTemplateKey(false, comms.templates), 'cpcv_assinado');
    assert.strictEqual(defaultTemplateKey(false, []), '');
    const src = readFileSync(new URL('../../resources/js/Components/TeamWhatsApp/TeamWhatsAppPanel.jsx', import.meta.url), 'utf8');
    // the choice is recomputed when the window changes, not only on mount
    assert.ok(/if \(lastWindowOpen !== windowOpen\)[\s\S]{0,120}setTemplate\(defaultTemplateKey\(windowOpen, templates\)\)/.test(src), 'window change resets the choice');
});

test('#1240: recolhido conta todas as comunicações (emails incluídos), não só o WhatsApp', () => {
    const onlyEmails = { ...comms, messages: [], timeline: [comms.timeline[1]] };
    const store = { getItem: () => 'collapsed', setItem: () => {} };
    globalThis.window = { localStorage: store };
    try {
        const html = renderPage(Panel, { panel: onlyEmails, userId: 1 });
        assert.ok(html.includes('Mostrar comunicações (1)'), html);
        assert.ok(!html.includes('(0)'), html);
    } finally {
        delete globalThis.window;
    }
});

test('#1240: as etiquetas de canal têm largura fixa (mensagens alinhadas)', () => {
    const html = renderPage(Panel, { panel: comms, userId: 1 });
    const chips = html.match(/<span class="shrink-0 self-start rounded-full[^"]*sm:mt-1 sm:w-20[^"]*"/g) || [];
    assert.strictEqual(chips.length, 2, html);
});

test('LF-1772: quem só lê não vê a janela nem os modelos; sem timeline (painel antigo) fica como antes', () => {
    const ro = renderPage(Panel, { panel: { ...comms, can_write: false, can_simulate_inbound: false }, userId: 1 });
    assert.ok(!ro.includes('data-testid="team-whatsapp-window"') && !ro.includes('data-testid="team-whatsapp-template"'), ro);
    assert.ok(ro.includes('Assunto: Lembrete'), 'reading the timeline is still allowed');
    const old = renderPage(Panel, { panel, userId: 1 });
    assert.ok(!old.includes('>Comunicações</h2>') && !old.includes('team-communications-timeline'), old);
});


// LF-1772 (fatia 2) — separador «Reunião».
const { MeetingForm } = await loadModule('Components/TeamWhatsApp/TeamWhatsAppPanel.jsx');
const meeting = {
    platforms: [{ key: 'zoom', label: 'Zoom' }, { key: 'meet', label: 'Google Meet' }, { key: 'teams', label: 'Microsoft Teams' }],
    consent: { state: 'pending', label: 'Consentimento para gravar pedido, à espera do cliente: sem ele a Mida não entra.', at_formatted: '01/07/2026 09:00' },
    has_email: true, authority_text: 'Confirmo que informei todos os participantes.', route: '/whatsapp-equipas/imobiliario/5/reunioes',
};

test('Reunião: separadores só com can_write e meeting; sem meeting fica só o WhatsApp', () => {
    const withTab = renderPage(Panel, { panel: { ...panel, meeting }, userId: 1 });
    assert.ok(withTab.includes('data-testid="team-composer-tab-meeting"'), withTab);
    assert.ok(withTab.includes('data-testid="team-composer-tab-whatsapp"'), withTab);
    // WhatsApp is the tab shown first.
    assert.ok(withTab.includes('Mensagem para o cliente') && !withTab.includes('data-testid="team-meeting-form"'), withTab);

    assert.ok(!renderPage(Panel, { panel, userId: 1 }).includes('team-composer-tab-meeting'));
    assert.ok(!renderPage(Panel, { panel: { ...panel, meeting, can_write: false, can_simulate_inbound: false }, userId: 1 }).includes('team-composer-tab-meeting'));
});

test('Reunião: o formulário tem plataformas, ligação, hora de Lisboa, a Mida e o estado do consentimento', () => {
    const html = renderPage(MeetingForm, { meeting, team: 'imobiliario' });
    for (const p of ['Zoom', 'Google Meet', 'Microsoft Teams']) assert.ok(html.includes(`>${p}</button>`), p);
    assert.ok(html.includes('type="url"') && html.includes('type="datetime-local"'), html);
    assert.ok(html.includes('hora de Lisboa'), html);
    assert.ok(html.includes('A Mida entra e faz a ata'), html);
    assert.ok(/data-state="pending"/.test(html) && html.includes('à espera do cliente') && html.includes('(01/07/2026 09:00)'), html);
    assert.ok(html.includes('O convite segue por email e por WhatsApp'), html);
    // Submit is off until there is a link and a time.
    assert.ok(/<button type="submit" disabled=""/.test(html), html);
    // The organiser declaration only appears once «A Mida» is ticked (client state).
    assert.ok(!html.includes('Confirmo que informei'), html);

    const noMail = renderPage(MeetingForm, { meeting: { ...meeting, has_email: false }, team: 'seguros' });
    assert.ok(noMail.includes('por WhatsApp (sem email do cliente)'), noMail);
});

test('Reunião: consentimento retirado desliga «A Mida entra»', () => {
    const html = renderPage(MeetingForm, { meeting: { ...meeting, consent: { state: 'withdrawn', label: 'O cliente retirou o consentimento para gravar: a Mida não entra.', at_formatted: null } }, team: 'imobiliario' });
    assert.ok(/id="team-meet-mida-imobiliario" type="checkbox" disabled=""/.test(html), html);
    assert.ok(html.includes('text-danger') && html.includes('retirou o consentimento'), html);
    const ok = renderPage(MeetingForm, { meeting, team: 'imobiliario' });
    assert.ok(!/id="team-meet-mida-imobiliario" type="checkbox" disabled=""/.test(ok), ok);
});

// #1247 validation: a refusal is its own state, and blocks the Mida the same way.
test('Reunião: consentimento recusado também desliga «A Mida entra»', () => {
    const html = renderPage(MeetingForm, { meeting: { ...meeting, consent: { state: 'refused', label: 'O cliente recusou a gravação: a Mida não entra.', at_formatted: null } }, team: 'imobiliario' });
    assert.ok(/id="team-meet-mida-imobiliario" type="checkbox" disabled=""/.test(html), html);
    assert.ok(html.includes('text-danger') && html.includes('recusou a gravação'), html);
});

test('Linha do tempo: reuniões com selo próprio, filtro «Reuniões» e «Abrir ligação»', () => {
    const timeline = [
        { key: 'meet-3', channel: 'meeting', direction: 'outbound', author: 'Ana Consultora', body: 'Reunião Zoom marcada para 03/07/2026 15:30 · convite por email e WhatsApp (simulação)', status_label: 'A Mida faz a ata', join_url: 'https://zoom.us/j/1', at_formatted: '01/07/2026 09:00' },
        { key: 'wa-1', channel: 'whatsapp', direction: 'outbound', author: 'Ana Consultora', body: 'Olá', status_label: 'Simulação — não enviado', at_formatted: '01/07/2026 08:00' },
    ];
    const html = renderPage(Panel, { panel: { ...panel, timeline, meeting }, userId: 1 });
    assert.ok(html.includes('>Reuniões</button>'), html);
    assert.ok(html.includes('bg-violet-100') && html.includes('>Reunião</span>'), html);
    assert.ok(html.includes('href="https://zoom.us/j/1"') && html.includes('Abrir ligação'), html);
    assert.ok(html.includes('rel="noopener noreferrer"'), html);
    // A WhatsApp row has no link.
    assert.strictEqual((html.match(/Abrir ligação/g) || []).length, 1, html);
});

// ------------------------------------------------- LF-100389 phase 2 (PR 1)

const proposalPanel = {
    ...panel,
    team: 'seguros', team_label: 'Seguros', client_name: 'Joana Tomadora', client_role: 'Tomador', client_phone: '+351 9•• ••• 678',
    messages: [
        { id: 7, direction: 'outbound', template: 'Modelo «Proposta recebida»', body: 'Olá Joana, a sua proposta foi submetida.', status: 'delivered', status_label: 'Entregue', status_tone: 'ok', author: 'Envio automático', at_formatted: '20/11/2026 10:00' },
        { id: 8, direction: 'outbound', body: 'Bom dia!', status: 'simulated', status_label: 'Simulação — não enviado', status_tone: 'simulated', author: 'Ana Consultora', at_formatted: '21/11/2026 10:00' },
        { id: 9, direction: 'outbound', template: 'Modelo «Apólice emitida»', recipient: 'para Joana Tomadora · •••678', failure: 'Não foi enviado: (#131030) Recipient phone number not in allowed list', body: 'Olá Joana, a sua apólice já está emitida.', status: 'failed', status_label: 'Falhou', status_tone: 'danger', author: 'Envio automático', at_formatted: '22/11/2026 10:00' },
    ],
};

test('fase 2: os envios automáticos aparecem com o nome do modelo e o estado em pt-PT, com a cor do seu significado', () => {
    const html = renderPage(Panel, { panel: proposalPanel, userId: 1 });
    assert.ok(html.includes('Modelo «Proposta recebida»') && html.includes('Modelo «Apólice emitida»'), html);
    assert.strictEqual((html.match(/data-testid="team-whatsapp-template-name"/g) || []).length, 2, 'only the template sends carry a name');
    assert.ok(/class="rounded-full px-2 py-0\.5 font-bold bg-success-light text-success"[^>]*data-tone="ok"[^>]*>Entregue</.test(html), html);
    assert.ok(/bg-danger-light text-danger"[^>]*data-tone="danger"[^>]*>Falhou</.test(html), html);
    // U5: a simulation keeps its phase-1 amber, not the warning tone.
    assert.ok(/bg-amber-100 text-amber-900"[^>]*data-tone="simulated"[^>]*>Simulação — não enviado</.test(html), html);
    assert.ok(!/bg-warning-light/.test(html), html);
    // U4/U7: to whom, and why it failed, in credit's wording.
    assert.ok(html.includes('para Joana Tomadora · •••678') && html.includes('Não foi enviado: (#131030) Recipient phone number not in allowed list'), html);
    assert.ok(/text-danger[^"]*" data-testid="team-whatsapp-failure"/.test(html), html);
    assert.ok(html.includes('Os envios automáticos (modelos) mostram o estado real do envio.'), html);
    const chips = html.match(/<span class="[^"]*"[^>]*data-testid="team-whatsapp-status"/g) || [];
    assert.strictEqual(chips.length, 3, html);
    // A chip with no tone (emails, meetings, real estate) keeps the phase-1 look too.
    assert.ok(/bg-amber-100 text-amber-900/.test(renderPage(Panel, { panel, userId: 1 })), 'real estate as before');
});

test('fase 2: na timeline também — nome do modelo e estado', () => {
    const timeline = proposalPanel.messages.map((m) => ({ key: `wa-${m.id}`, channel: 'whatsapp', ...m }));
    const html = renderPage(Panel, { panel: { ...proposalPanel, timeline }, userId: 1 });
    assert.ok(/data-testid="team-communications-timeline"[\s\S]*Modelo «Proposta recebida»[\s\S]*>Entregue</.test(html), html);
});

test('fase 2: na página da proposta o painel usa o cartão e o título da página', () => {
    const html = renderPage(Panel, { panel: { ...proposalPanel, timeline: [] }, userId: 1, look: 'proposal', className: '' });
    assert.ok(/<h2 class="mb-4 text-xl font-bold uppercase text-primary">Comunicações<\/h2>/.test(html), html);
    assert.ok(/data-testid="team-whatsapp-panel"/.test(html) && html.includes('rounded-2xl bg-white p-4 sm:p-6 lg:p-8'), html);
    // The policy keeps its own look.
    const onPolicy = renderPage(Panel, { panel: { ...proposalPanel, timeline: [] }, userId: 1 });
    assert.ok(onPolicy.includes('<h2 class="mb-3 text-lg font-bold text-neutral-900">Comunicações</h2>'), onPolicy);
});

test('UX U1: janela fechada sem modelo aplicável — nada pré-escolhido, nada para enviar, e diz porquê', () => {
    const html = renderPage(Panel, { panel: { ...proposalPanel, timeline: [], templates: [], window: { open: false, until: null, until_formatted: null } }, userId: 1 });
    assert.ok(html.includes('ainda não há modelo para esta fase'), html);
    assert.ok(!/<textarea/.test(html) && !html.includes('>Enviar<') && !html.includes('data-testid="team-whatsapp-template"'), html);
});

test('UX U2: sem linha de consentimento quando o servidor não a manda (o bloqueio diz tudo)', () => {
    const html = renderPage(Panel, { panel: { ...proposalPanel, consent: null, can_write: false, write_blocked_label: 'Sem mensagens nem convites: os dados desta proposta foram ou vão ser apagados (RGPD).' }, userId: 1 });
    assert.strictEqual((html.match(/apagados \(RGPD\)/g) || []).length, 1, html);
    assert.ok(!html.includes('Autorização de WhatsApp'), html);
});

test('UX U6 + U8: data na linha do autor sem quebrar; filtros e «Recolher» com 44 px; campos a 16 px no telemóvel; «Enviar» livre da Mida', () => {
    const timeline = proposalPanel.messages.map((m) => ({ key: `wa-${m.id}`, channel: 'whatsapp', ...m }));
    const html = renderPage(Panel, { panel: { ...proposalPanel, timeline, templates: comms.templates, window: { open: true, until_formatted: '24/11/2026 10:00' } }, userId: 1 });
    assert.ok(/<p class="flex items-start justify-between gap-2[^"]*"><span class="min-w-0 break-words">/.test(html), html);
    assert.ok(/<span class="shrink-0 whitespace-nowrap font-normal/.test(html), html);
    assert.ok(!/min-h-\[36px\]/.test(html), 'no 36 px targets left');
    assert.ok(/<textarea[^>]*class="[^"]*text-base[^"]*sm:text-sm/.test(html) && /<select[^>]*class="[^"]*text-base sm:text-sm/.test(html), html);
    assert.ok(/<div class="mr-14 grid sm:mr-0[^"]*"><button type="submit"/.test(html), html);
});

test('UX U15: depois de enviar, o foco volta à caixa e uma região viva diz o que aconteceu', () => {
    const src = readFileSync(new URL('../../resources/js/Components/TeamWhatsApp/TeamWhatsAppPanel.jsx', import.meta.url), 'utf8');
    // Without preserveState Inertia remounts the page and the focus falls to <body>.
    assert.ok(/router\.post\(url,[\s\S]{0,300}preserveState: true/.test(src), 'preserveState on the send');
    assert.ok(/onSuccess: \(\) => \{\s*reset\(""\);\s*setAnnounce\(done\);\s*focus\?\.current\?\.focus\(\);/.test(src), 'focus and announce on success');
    assert.ok(/focus: template \? templateRef : bodyRef/.test(src), 'back to the box the user wrote in');
    const html = renderPage(Panel, { panel, userId: 1 });
    assert.ok(/<p class="sr-only" role="status" aria-live="polite" data-testid="team-whatsapp-announce"><\/p>/.test(html), html);
});

console.log(`${passed} passed`);
