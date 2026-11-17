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
    assert.ok(html.includes('Nada é enviado ao cliente'), html);
    assert.ok(html.includes('Visita quinta às 15h?') && html.includes('Quinta está ótimo.'), html);
});

test('caixa de escrita só com can_write; simulador só com can_simulate_inbound', () => {
    const full = renderPage(Panel, { panel, userId: 1 });
    assert.ok(full.includes('Mensagem para o cliente'), full);
    assert.ok(full.includes('Simular mensagem do cliente (só DEV)'), full);

    const readOnly = renderPage(Panel, { panel: { ...panel, can_write: false, can_simulate_inbound: false }, userId: 1 });
    assert.ok(!readOnly.includes('Mensagem para o cliente'), readOnly);
    assert.ok(!readOnly.includes('Simular mensagem do cliente'), readOnly);
    assert.ok(readOnly.includes('Pode ler a conversa, mas não escrever ao cliente.'), readOnly);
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
    const chips = html.match(/<span class="mt-1 w-20 shrink-0[^"]*"/g) || [];
    assert.strictEqual(chips.length, 2, html);
});

test('LF-1772: quem só lê não vê a janela nem os modelos; sem timeline (painel antigo) fica como antes', () => {
    const ro = renderPage(Panel, { panel: { ...comms, can_write: false, can_simulate_inbound: false }, userId: 1 });
    assert.ok(!ro.includes('data-testid="team-whatsapp-window"') && !ro.includes('data-testid="team-whatsapp-template"'), ro);
    assert.ok(ro.includes('Assunto: Lembrete'), 'reading the timeline is still allowed');
    const old = renderPage(Panel, { panel, userId: 1 });
    assert.ok(!old.includes('>Comunicações</h2>') && !old.includes('team-communications-timeline'), old);
});

console.log(`${passed} passed`);
