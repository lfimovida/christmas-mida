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
    tabFromSearch,
    urlWithTab,
} from '../../resources/js/lib/insuranceDetailTabs.js';

const src = (p) => readFileSync(new URL(`../../resources/js/${p}`, import.meta.url), 'utf8');

test('os separadores da proposta e da apólice, pela ordem aprovada, em pt-PT', () => {
    assert.deepEqual(PROPOSAL_TABS.map((t) => t.label), ['Resumo', 'Pessoas e RGPD', 'Documentos', 'Estado e notas', 'Comunicações']);
    assert.deepEqual(POLICY_TABS.map((t) => t.label), ['Resumo', 'Recibos', 'Comunicações', 'Histórico']);
});

test('proposta: «Pessoas e RGPD» só com o RGPD dos seguros ligado; «Documentos» nunca para um coordenador; «Comunicações» só com um dos blocos', () => {
    assert.deepEqual(availableProposalTabs({ rgpd: true, documents: true, communications: true }), ['resumo', 'pessoas', 'documentos', 'estado', 'comunicacoes']);
    assert.ok(!availableProposalTabs({ rgpd: false, documents: true, communications: true }).includes('pessoas'), 'flag do RGPD desligada');
    assert.ok(!availableProposalTabs({ rgpd: true, documents: false, communications: true }).includes('documentos'), 'coordenador');
    assert.ok(!availableProposalTabs({ rgpd: true, documents: true, communications: false }).includes('comunicacoes'), 'sem consentimento nem conversa');
    // Resumo e Estado existem sempre, e Resumo é o primeiro (o que abre por omissão).
    assert.deepEqual(availableProposalTabs({ documents: false }), ['resumo', 'estado']);
});

test('apólice: «Recibos» só com recibos; «Comunicações» só com um dos blocos; Resumo e Histórico sempre', () => {
    assert.deepEqual(availablePolicyTabs({ receipts: true, communications: true }), ['resumo', 'recibos', 'comunicacoes', 'historico']);
    assert.deepEqual(availablePolicyTabs({}), ['resumo', 'historico']);
});

test('qual abre: ?tab= de um separador que existe, senão o Resumo; a âncora ganha', () => {
    const all = availableProposalTabs({ rgpd: true, documents: true, communications: true });
    assert.equal(initialInsuranceTab('', '', all), 'resumo');
    assert.equal(initialInsuranceTab('?tab=estado', '', all), 'estado');
    assert.equal(initialInsuranceTab('?tab=nao-existe', '', all), 'resumo');
    assert.equal(initialInsuranceTab('?tab=estado', '#comunicacoes', all), 'comunicacoes');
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
    assert.deepEqual(insuranceTabBadges({ awaiting_reply: 2 }), { comunicacoes: 2 });
    assert.deepEqual(insuranceTabBadges({ awaiting_reply: 0 }), { comunicacoes: 0 });
    assert.deepEqual(insuranceTabBadges(null), { comunicacoes: 0 });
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
    assert.match(src('Pages/RealEstateProcesses/Detail.jsx'), /<DetailTabsBar id="re-detail-tabs" tabs=\{RE_DETAIL_TABS\} available=\{detailTabs\} badges=\{badges\} ariaLabel="Secções do processo" testIdPrefix="re-tab-" \/>/);
    // Sticky on a phone under the dialogs (z-20 < z-50), scrolling sideways when needed.
    const bar = src('Components/DetailTabsBar.jsx');
    assert.match(bar, /overflow-x-auto[^"]*max-lg:sticky max-lg:top-0 max-lg:z-20/);
});

test('o cabeçalho da proposta tem as ações sobre a proposta e a apólice; nenhum cartão ficou de fora', () => {
    const code = src('Pages/Proposal/ReviewInsuranceProposal.jsx');
    const header = code.slice(code.indexOf('{/* Page Header'), code.indexOf('<Tabs value='));
    for (const action of ['Cancelar Apólice', 'Reativar Apólice', 'Cancelar Proposta', 'Reativar Proposta', 'Eliminar Proposta e Apólice']) {
        assert.ok(header.includes(action), `${action} above the tabs`);
    }
    const tab = (id) => {
        const start = code.indexOf(`<TabsContent value="${id}"`);
        return code.slice(start, code.indexOf('</TabsContent>', start));
    };
    assert.match(tab('resumo'), /<DetailsProposal[\s\S]*<AssignmentCard[\s\S]*Editar número[\s\S]*Editar API[\s\S]*<PolicyPriceHistory[\s\S]*<PolicyNumberHistory/);
    assert.match(tab('pessoas'), /<InsurancePeopleRgpd/);
    assert.match(tab('documentos'), /Documentos de Identificação[\s\S]*Documento Importante/);
    assert.match(tab('estado'), /Ver atualizações de estado[\s\S]*Atribuir estado/);
    assert.match(tab('comunicacoes'), /<ContactConsentSection[\s\S]*<TeamWhatsAppPanel/);
    const policy = src('Pages/Proposal/ReviewPolicy.jsx');
    const ptab = (id) => {
        const start = policy.indexOf(`<TabsContent value="${id}"`);
        return policy.slice(start, policy.indexOf('</TabsContent>', start));
    };
    assert.match(ptab('resumo'), /Informação da Apólice[\s\S]*Editar número[\s\S]*Valores API[\s\S]*Consultor/);
    assert.match(ptab('recibos'), /<MbReceiptsTable/);
    assert.match(ptab('comunicacoes'), /<ContactConsentSection[\s\S]*<TeamWhatsAppPanel/);
    assert.match(ptab('historico'), /<PolicyPriceHistory[\s\S]*<PolicyNumberHistory[\s\S]*Apólice importada/);
});
