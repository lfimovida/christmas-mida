// LF-100389 (fase 1) — painel «WhatsApp <equipa>» na apólice e no processo de
// imobiliário. O servidor decide quem vê e quem escreve; o componente desenha o
// que recebeu. Aqui prova-se: os dois sentidos, o selo «Simulação — não
// enviado» em cada mensagem e o aviso geral, a caixa de escrita só com
// can_write, o simulador de recebidas só com can_simulate_inbound, e nada sem
// painel (flag desligada).
//
// Correr: `node tests/js/teamWhatsAppPanel.test.mjs`.
import assert from 'node:assert';
import { loadModule, renderPage } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const Panel = (await loadModule('Components/TeamWhatsApp/TeamWhatsAppPanel.jsx')).default;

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

console.log(`${passed} passed`);
