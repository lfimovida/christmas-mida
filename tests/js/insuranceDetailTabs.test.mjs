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
    atRiskNoticeUrl,
    tabFromSearch,
    urlWithTab,
} from '../../resources/js/lib/insuranceDetailTabs.js';
import { rgpdPendingActions, rgpdSendLabel } from '../../resources/js/lib/insuranceRgpd.js';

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

// U9 / R2: what the RGPD block needs from this viewer — counted on the server
// (InsuranceRgpdController::pendingActions); the page only renders it.
test('«Pessoas e RGPD» mostra o que o servidor conta para quem vê; nenhuma regra repetida no JS', () => {
    const data = { pending_actions: { unsent: 1, erasure: true, erasure_to_confirm: false, count: 1 } };
    assert.deepEqual(rgpdPendingActions(data), { unsent: 1, erasure: true, total: 1 });
    assert.equal(insuranceTabBadges(null, data).pessoas, 1);
    assert.equal(insuranceBadgeLabel(2, 'pessoas'), '2 assuntos de RGPD por tratar');
    // An erasure nobody here confirms is told, not counted.
    assert.deepEqual(rgpdPendingActions({ pending_actions: { unsent: 0, erasure: true, erasure_to_confirm: false, count: 0 } }), { unsent: 0, erasure: true, total: 0 });
    assert.equal(rgpdPendingActions(null).total, 0);
    assert.doesNotMatch(src('lib/insuranceRgpd.js'), /const UNSENT/, 'the rule lives on the server only');
});

test('U25: «Enviar pedido» enquanto o pedido nunca saiu; «Reenviar» depois de sair ou de falhar', () => {
    assert.equal(rgpdSendLabel({ state: 'pending' }), 'Enviar pedido');
    assert.equal(rgpdSendLabel({ state: 'none' }), 'Enviar pedido');
    assert.equal(rgpdSendLabel({ state: 'sent' }), 'Reenviar pedido');
    assert.equal(rgpdSendLabel({ state: 'send_failed' }), 'Reenviar pedido');
    assert.equal(rgpdSendLabel({ state: 'pending' }, true), 'A enviar…');
    assert.match(src('Components/Proposals/Review/InsurancePeopleRgpd.jsx'), /\{rgpdSendLabel\(person, busy === `resend-\$\{key\}`\)\}/);
});

test('R1 / U20: cada aviso de seguros no sino abre a proposta no separador do assunto; os outros o Resumo', () => {
    assert.equal(insuranceNotificationTab('insurance_rgpd_request_failed'), 'pessoas');
    for (const type of ['insurance_rgpd_consent_rejected', 'insurance_cc_read_contested', 'insurance_rgpd_erasure_reminder']) {
        assert.equal(insuranceNotificationTab(type), 'pessoas', type);
    }
    assert.equal(insuranceNotificationTab('insurance_contact_refused_all'), 'comunicacoes');
    // U20: each of them has a case in the bell's click switch (they did nothing).
    const bell = src('Pages/Notifications/Index.jsx');
    for (const type of ['insurance_rgpd_request_failed', 'insurance_rgpd_consent_rejected', 'insurance_cc_read_contested', 'insurance_rgpd_erasure_reminder', 'insurance_contact_refused_all']) {
        assert.match(bell, new RegExp(`case '${type}':`), type);
    }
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
    // U21/U23: the status card has a heading and the current status; who cannot change it reads a summary.
    assert.match(tab('resumo'), /Estado da proposta[\s\S]*\{isReadOnly \? statusSummary : \(/);
    assert.match(code, /const statusSummary = \([\s\S]*Estado atual[\s\S]*\{readOnlyNotes\}[\s\S]*Só leitura/);
    assert.doesNotMatch(code, /Apenas visualização/);
    // R4: no dead block left.
    assert.doesNotMatch(code, /\{false && \(/);
    // U24: on a phone, who can change the status gets that card first.
    assert.match(tab('resumo'), /isReadOnly \? "" : "order-2 lg:order-1"[\s\S]*isReadOnly \? "" : "order-1 lg:order-2"/);
    // U22: «Abrir Pessoas e RGPD» moves the focus to that tab.
    assert.match(code, /querySelector\('\[data-testid="proposal-tab-pessoas"\]'\)\?\.focus\(/);
    // R3: the form posts no tab (it lives only on Resumo).
    assert.match(code, /post\(route\("proposal\.review-insurance-specific-post", \{ id: proposal\.id \}\)/);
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
    // R3: one list, on the server (Policy::PAYMENT_STATUS_LABELS).
    assert.doesNotMatch(policy, /all_paid/);
    assert.match(policy, /policy\.current_payment_status_label/);
    // U14: the number is text, never a clipped input.
    assert.match(policy, /data-testid="policy-number-value">\{policy\.number/);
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
    // U13: a plain rule, outline style included (the utility only set the width).
    const css = readFileSync(new URL('../../resources/css/app.css', import.meta.url), 'utf8');
    assert.match(css, /@media \(forced-colors: active\) \{\s*\[role="tab"\]\[data-state="active"\] \{\s*outline: 2px solid CanvasText;/);
    // The active tab scrolled into view (sideways only).
    assert.match(bar, /querySelector\('\[role="tab"\]\[data-state="active"\]'\)/);
    assert.doesNotMatch(bar, /scrollIntoView/);
});

test('cartão «Informações da Apólice» da proposta: o número é texto que quebra, como na apólice (U14); «Número atual» em pt-PT', () => {
    const code = src('Pages/Proposal/ReviewInsuranceProposal.jsx');
    // A read-only input cut «DEMO-WA-20261124082256» at 1280 px; text wraps at any width.
    assert.match(code, /<p className="[^"]*break-all[^"]*" data-testid="proposal-policy-number-value">\{policy\.number \|\| "N\/A"\}<\/p>/);
    assert.doesNotMatch(code, /value=\{policy\.number \|\| "N\/A"\}/, 'no input for the number');
    for (const page of ['Pages/Proposal/ReviewInsuranceProposal.jsx', 'Pages/Proposal/ReviewPolicy.jsx']) {
        assert.match(src(page), />Número atual</, `${page}: pt-PT`);
        assert.doesNotMatch(src(page), /Número actual/, `${page}: pt-PT`);
    }
});

test('«Apólice em Risco»: a apólice abre em «Recibos», também nos avisos guardados antes dos separadores', () => {
    // A notice stored before the tabs (also in production): the bare policy URL.
    assert.equal(atRiskNoticeUrl('/proposta/revisao/apolice/109'), '/proposta/revisao/apolice/109?tab=recibos');
    assert.equal(atRiskNoticeUrl('/proposta/revisao/apolice/109/'), '/proposta/revisao/apolice/109/?tab=recibos');
    // Other parameters and the anchor stay; an absolute URL stays absolute.
    assert.equal(atRiskNoticeUrl('/proposta/revisao/apolice/109?from=bell#x'), '/proposta/revisao/apolice/109?from=bell&tab=recibos#x');
    assert.equal(atRiskNoticeUrl('https://lfimovida.pt/proposta/revisao/apolice/7'), 'https://lfimovida.pt/proposta/revisao/apolice/7?tab=recibos');
    // A URL that already names a tab (new notices) and the «Apólices em Risco» list are untouched.
    assert.equal(atRiskNoticeUrl('/proposta/revisao/apolice/109?tab=recibos'), '/proposta/revisao/apolice/109?tab=recibos');
    assert.equal(atRiskNoticeUrl('/proposta/revisao/apolice/109?tab=historico'), '/proposta/revisao/apolice/109?tab=historico');
    assert.equal(atRiskNoticeUrl('/lembretes/apolices-em-risco?search=RV123'), '/lembretes/apolices-em-risco?search=RV123');
    assert.equal(atRiskNoticeUrl('/proposta/revisao/apolice'), '/proposta/revisao/apolice');
    assert.equal(atRiskNoticeUrl(undefined), undefined);
    assert.equal(atRiskNoticeUrl(''), '');

    // The bell visits it; the list links the policy number on «Recibos» too.
    assert.match(src('Pages/Notifications/Index.jsx'), /case 'policy_payment_at_risk':[\s\S]{0,300}router\.visit\(atRiskNoticeUrl\(data\.url\) \|\| route\('reminders\.at-risk'\)\)/);
    assert.match(src('Pages/Reminders/AtRisk.jsx'), /route\("proposal\.review-policy", \{ id: p\.policy_id, tab: "recibos" \}\)/);
});

test('barra a 390 px: o separador ativo fica todo à vista, fora do esbatido; no fim não sobra esbatido', async () => {
    const { tabRevealScrollLeft } = await import('../../resources/js/lib/processDetailTabs.js');
    const FADE = 48;
    const visible = (s, tab, view) => tab.tabLeft >= s + (s > 1 ? FADE : 0) && tab.tabLeft + tab.tabWidth <= s + view.clientWidth - (s < view.scrollWidth - view.clientWidth - 1 ? FADE : 0);

    // Walker at 390 px: the fallback font first (max scroll 121), then BwModelica swaps in
    // and the list grows (max 137). The last tab is revealed on the new widths: all the way.
    const before = { clientWidth: 342, scrollWidth: 463 };
    const last = { tabLeft: 330, tabWidth: 129 };
    assert.equal(tabRevealScrollLeft({ ...last, scrollLeft: 0, ...before }, FADE), 121);
    const after = { clientWidth: 342, scrollWidth: 479 };
    const grown = { tabLeft: 330, tabWidth: 145 };
    const s = tabRevealScrollLeft({ ...grown, scrollLeft: 121, ...after }, FADE);
    assert.equal(s, 137, 'the end: no right fade or arrow');
    assert.ok(visible(s, grown, after));

    // A middle tab on the right is kept a whole fade away from the edge (it was 24 px, under the 48 px fade).
    const middle = { tabLeft: 200, tabWidth: 120 };
    const m = tabRevealScrollLeft({ ...middle, scrollLeft: 0, ...after }, FADE);
    assert.equal(m, 26);
    assert.ok(visible(m, middle, after), 'clear of the right fade');
    // …and on the left; the first tab goes back to 0 (no left fade).
    assert.equal(tabRevealScrollLeft({ tabLeft: 120, tabWidth: 80, scrollLeft: 137, ...after }, FADE), 72);
    assert.equal(tabRevealScrollLeft({ tabLeft: 4, tabWidth: 90, scrollLeft: 137, ...after }, FADE), 0);
    // Already in view and clear: nothing moves.
    assert.equal(tabRevealScrollLeft({ tabLeft: 120, tabWidth: 80, scrollLeft: 30, ...after }, FADE), 30);

    // The bar: the same fade width, and the reveal runs again when the bar or its tabs change size
    // (the font swap, a badge) — not only when the active tab changes.
    const bar = src('Components/DetailTabsBar.jsx');
    assert.match(bar, /const FADE_PX = 48;/);
    assert.match(bar, /flex w-12 items-center/, 'the fade is w-12 = 48 px');
    assert.match(bar, /tabRevealScrollLeft\(\{[\s\S]*?\}, FADE_PX\)/);
    assert.match(bar, /new ResizeObserver\(\(\) => reveal\(\)\)[\s\S]*observer\.observe\(el\);[\s\S]*observer\.observe\(el\.firstElementChild\)/);
});
