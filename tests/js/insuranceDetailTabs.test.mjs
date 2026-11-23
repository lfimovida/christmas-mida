// LF-100389 fase 2 — a proposta de seguro e a apólice em separadores (Ricardo,
// 23/11/2026): quais existem para cada perfil, qual abre (URL e âncora), o
// número de «Comunicações», e a barra partilhada com o imobiliário.
//
// Correr: `node tests/js/insuranceDetailTabs.test.mjs`.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    PROPOSAL_TABS,
    POLICY_TABS,
    availableProposalTabs,
    availablePolicyTabs,
    insuranceTabFromHash,
    initialInsuranceTab,
    insuranceTabBadges,
    insuranceBadgeLabel,
    insuranceNotificationTab,
    tabFromSearch,
    urlWithTab,
} from '../../resources/js/lib/insuranceDetailTabs.js';
import { rgpdPendingActions } from '../../resources/js/lib/insuranceRgpd.js';

const src = (p) => readFileSync(new URL(`../../resources/js/${p}`, import.meta.url), 'utf8');

test('os separadores da proposta e da apólice, pela ordem aprovada, em pt-PT', () => {
    // D1 (Ricardo, 23/11): four tabs; the status form is on Resumo.
    assert.deepEqual(PROPOSAL_TABS.map((t) => t.label), ['Resumo', 'Pessoas e RGPD', 'Documentos', 'Comunicações']);
    assert.deepEqual(POLICY_TABS.map((t) => t.label), ['Resumo', 'Recibos', 'Comunicações', 'Histórico']);
});

test('proposta: «Pessoas e RGPD» só com o RGPD dos seguros ligado; «Documentos» nunca para um coordenador; «Comunicações» só com um dos blocos', () => {
    assert.deepEqual(availableProposalTabs({ rgpd: true, documents: true, communications: true }), ['resumo', 'pessoas', 'documentos', 'comunicacoes']);
    assert.ok(!availableProposalTabs({ rgpd: false, documents: true, communications: true }).includes('pessoas'), 'flag do RGPD desligada');
    assert.ok(!availableProposalTabs({ rgpd: true, documents: false, communications: true }).includes('documentos'), 'coordenador');
    assert.ok(!availableProposalTabs({ rgpd: true, documents: true, communications: false }).includes('comunicacoes'), 'sem consentimento nem conversa');
    // Resumo existe sempre e é o primeiro (o que abre por omissão).
    assert.deepEqual(availableProposalTabs({ documents: false }), ['resumo']);
});

test('apólice: «Recibos» só com recibos; «Comunicações» só com um dos blocos; Resumo e Histórico sempre', () => {
    assert.deepEqual(availablePolicyTabs({ receipts: true, communications: true }), ['resumo', 'recibos', 'comunicacoes', 'historico']);
    assert.deepEqual(availablePolicyTabs({}), ['resumo', 'historico']);
});

test('qual abre: ?tab= de um separador que existe, senão o Resumo; a âncora ganha', () => {
    const all = availableProposalTabs({ rgpd: true, documents: true, communications: true });
    assert.equal(initialInsuranceTab('', '', all), 'resumo');
    assert.equal(initialInsuranceTab('?tab=documentos', '', all), 'documentos');
    assert.equal(initialInsuranceTab('?tab=nao-existe', '', all), 'resumo');
    // D1: an old link to the retired «Estado e notas» opens Resumo, where the form is.
    assert.equal(initialInsuranceTab('?tab=estado', '', all), 'resumo');
    assert.equal(initialInsuranceTab('?tab=documentos', '#comunicacoes', all), 'comunicacoes');
    assert.equal(insuranceTabFromHash('#autorizacao-contacto', all), 'comunicacoes');
    assert.equal(insuranceTabFromHash('#rgpd', all), 'pessoas');
    // An anchor to a hidden tab falls back to ?tab= / Resumo (a coordinator has no «Comunicações»).
    const coordinator = availableProposalTabs({ rgpd: true, documents: false, communications: false });
    assert.equal(insuranceTabFromHash('#comunicacoes', coordinator), null);
    assert.equal(initialInsuranceTab('?tab=documentos', '#comunicacoes', coordinator), 'resumo');
    assert.equal(tabFromSearch('?tab=recibos', availablePolicyTabs({ receipts: false })), 'resumo');
});

test('o URL leva o separador, sem ?tab= no Resumo, e mantém o resto', () => {
    const all = availablePolicyTabs({ receipts: true, communications: true });
    assert.equal(urlWithTab('https://x.test/apolices/5?a=1', 'comunicacoes', all), 'https://x.test/apolices/5?a=1&tab=comunicacoes');
    assert.equal(urlWithTab('https://x.test/apolices/5?tab=recibos', 'resumo', all), 'https://x.test/apolices/5');
});

test('«Comunicações» conta as mensagens do cliente por responder, nunca um total, e nada sem número', () => {
    assert.equal(insuranceTabBadges({ awaiting_reply: 2 }).comunicacoes, 2);
    assert.equal(insuranceTabBadges({ awaiting_reply: 0 }).comunicacoes, 0);
    assert.equal(insuranceTabBadges(null).comunicacoes, 0);
    assert.equal(insuranceBadgeLabel(1, 'comunicacoes'), '1 mensagem do cliente por responder');
});

// U9: what the RGPD block needs from the team.
const person = (state) => ({ state });
test('«Pessoas e RGPD» marca os pedidos por enviar e um apagamento por confirmar; nada à espera do cliente', () => {
    const data = { consent_enabled: true, people: [person('pending'), person('send_failed'), person('sent'), person('signed')], erasure: null, erased_on: null };
    assert.deepEqual(rgpdPendingActions(data), { unsent: 2, erasure: null, total: 2 });
    assert.equal(insuranceTabBadges(null, data).pessoas, 2);
    assert.equal(insuranceBadgeLabel(2, 'pessoas'), '2 assuntos de RGPD por tratar');
    const erasure = { role: 'Tomador', withdrawn: true, date: '23/11/2026', can_confirm: true };
    assert.equal(rgpdPendingActions({ ...data, people: [person('sent')], erasure }).total, 1);
    assert.equal(rgpdPendingActions({ ...data, erased_on: '24/11/2026' }).total, 0, 'erased: nothing left to do');
    assert.equal(rgpdPendingActions({ ...data, consent_enabled: false }).total, 0, 'flag off');
    assert.equal(rgpdPendingActions(null).total, 0);
});

test('R1: «Pedido RGPD não enviado» abre «Pessoas e RGPD»; os outros avisos o Resumo', () => {
    assert.equal(insuranceNotificationTab('insurance_rgpd_request_failed'), 'pessoas');
    for (const type of ['proposal_status_changed', 'proposal_assigned', 'proposal_approved', 'new_insurance_proposal', 'policy_created']) {
        assert.equal(insuranceNotificationTab(type), null, type);
    }
    const page = src('Pages/Notifications/Index.jsx');
    assert.match(page, /const tab = insuranceNotificationTab\(notificationType\);[\s\S]{0,120}route\('proposal\.review-insurance-specific', \{ id: proposalId, \.\.\.\(tab \? \{ tab \} : \{\}\) \}\)/);
});

test('a barra é uma só (DetailTabsBar) no imobiliário, na proposta e na apólice, com painéis montados', () => {
    for (const page of ['Pages/RealEstateProcesses/Detail.jsx', 'Pages/Proposal/ReviewInsuranceProposal.jsx', 'Pages/Proposal/ReviewPolicy.jsx']) {
        const code = src(page);
        assert.match(code, /<DetailTabsBar /, page);
        assert.doesNotMatch(code, /<TabsList/, `${page}: no hand-made tab list`);
        const contents = code.match(/<TabsContent [^>]*>/g) || [];
        assert.ok(contents.length >= 3 && contents.every((c) => c.includes('forceMount') && c.includes('data-[state=inactive]:hidden')), page);
    }
    // The real estate bar keeps its id, label and test ids.
    assert.match(src('Pages/RealEstateProcesses/Detail.jsx'), /<DetailTabsBar id="re-detail-tabs" tabs=\{RE_DETAIL_TABS\} available=\{detailTabs\} activeTab=\{activeTab\} badges=\{badges\} ariaLabel="Secções do processo" testIdPrefix="re-tab-" \/>/);
    // Sticky on a phone under the dialogs (z-20 < z-50), scrolling sideways when needed.
    const bar = src('Components/DetailTabsBar.jsx');
    assert.match(bar, /max-lg:sticky max-lg:top-0 max-lg:z-20/);
    assert.match(bar, /ref=\{scroller\} className="relative overflow-x-auto"/);
    // D3: credit uses the same bar, not sticky (as before), and the same tab state.
    const credit = src('Pages/ProcessManagement/Detail.jsx');
    assert.match(credit, /<DetailTabsBar tabs=\{DETAIL_TABS\} available=\{detailTabs\} activeTab=\{activeTab\} ariaLabel="Secções do processo" sticky=\{false\} \/>/);
    for (const page of ['Pages/ProcessManagement/Detail.jsx', 'Pages/RealEstateProcesses/Detail.jsx', 'Pages/Proposal/ReviewInsuranceProposal.jsx', 'Pages/Proposal/ReviewPolicy.jsx']) {
        assert.match(src(page), /useDetailTab\(detailTabs/, `${page}: the shared tab state`);
        assert.match(src(page), /onValueChange=\{chooseTab\}/, `${page}: a user's pick drops the anchor (U17)`);
    }
});

test('o cabeçalho da proposta tem as ações sobre a proposta e a apólice; nenhum cartão ficou de fora', () => {
    const code = src('Pages/Proposal/ReviewInsuranceProposal.jsx');
    const header = code.slice(code.indexOf('{/* Page Header'), code.indexOf('<Tabs value='));
    for (const action of ['Cancelar Apólice', 'Reativar Apólice', 'Cancelar Proposta', 'Reativar Proposta', 'Eliminar Proposta e Apólice', 'Ver apólice']) {
        assert.ok(header.includes(action), `${action} above the tabs`);
    }
    // U10: cancelling the policy is reversible — dark, like «Cancelar Proposta»; only delete is red.
    assert.match(header, /<Button variant="dark"\s+type="button"\s+onClick=\{\(\) => setIsCancelDialogOpen\(true\)\}/);
    assert.equal((header.match(/variant="danger"/g) || []).length, 1, 'only «Eliminar» is red');
    const tab = (id) => {
        const start = code.indexOf(`<TabsContent value="${id}"`);
        return code.slice(start, code.indexOf('</TabsContent>', start));
    };
    // D1: Resumo = details + assignment on the left; status form, then the policy on the right.
    assert.match(tab('resumo'), /\{rgpdNotice\}[\s\S]*<DetailsProposal[\s\S]*<AssignmentCard[\s\S]*Ver atualizações de estado[\s\S]*Atribuir estado[\s\S]*Editar número[\s\S]*Editar API[\s\S]*<PolicyPriceHistory[\s\S]*<PolicyNumberHistory/);
    assert.doesNotMatch(code, /value="estado"/);
    assert.match(tab('pessoas'), /<InsurancePeopleRgpd/);
    assert.match(tab('documentos'), /Documentos de Identificação[\s\S]*Documento Importante/);
    // U16: every panel the same width.
    assert.doesNotMatch(code, /<TabsContent [^>]*max-w-/);
    // U19: the status is a radio group; U11: a read-only viewer reads the note as text.
    assert.match(tab('resumo'), /<SingleSelectionInput\s+variant="radio"\s+title="Atribuir estado"/);
    assert.match(tab('resumo'), /\{isReadOnly \? readOnlyNotes : \(/);
    assert.match(code, /só leitura/);
    // U18: money in the app's pt-PT format.
    assert.doesNotMatch(code, /`€ \$\{parseFloat/);
    assert.match(code, /formatMoneyPt\(policy\.base_api/);
    assert.match(tab('comunicacoes'), /<ContactConsentSection[\s\S]*<TeamWhatsAppPanel/);
    const policy = src('Pages/Proposal/ReviewPolicy.jsx');
    const ptab = (id) => {
        const start = policy.indexOf(`<TabsContent value="${id}"`);
        return policy.slice(start, policy.indexOf('</TabsContent>', start));
    };
    assert.match(ptab('resumo'), /Informação da Apólice[\s\S]*Editar número[\s\S]*Valores API[\s\S]*Consultor/);
    // U18: payment status in pt-PT; the link back to the proposal; U14: number and button stack on a phone.
    assert.match(policy, /all_paid: "Tudo pago"/);
    assert.match(policy, /PAYMENT_STATUS_LABELS\[policy\.current_payment_status\]/);
    assert.match(policy, /proposalLink\.label/);
    assert.match(policy, /flex flex-col gap-2 sm:flex-row sm:items-end/);
    assert.match(ptab('recibos'), /<MbReceiptsTable/);
    assert.match(ptab('comunicacoes'), /<ContactConsentSection[\s\S]*<TeamWhatsAppPanel/);
    assert.match(ptab('historico'), /<PolicyPriceHistory[\s\S]*<PolicyNumberHistory[\s\S]*Apólice importada/);
});

test('U12/U13: a barra diz que desliza, os separadores têm 44 px ao toque e o ativo tem contorno em cores forçadas', () => {
    const bar = src('Components/DetailTabsBar.jsx');
    assert.match(bar, /edges\.right && edge\("right"\)/);
    assert.match(bar, /edges\.left && edge\("left"\)/);
    assert.match(bar, /bg-gradient-to-l/);
    assert.match(bar, /\[@media\(pointer:coarse\)\]:min-h-\[44px\]/);
    assert.match(bar, /forced-colors:data-\[state=active\]:outline /);
    // The active tab scrolled into view (sideways only).
    assert.match(bar, /querySelector\('\[role="tab"\]\[data-state="active"\]'\)/);
    assert.doesNotMatch(bar, /scrollIntoView/);
});
