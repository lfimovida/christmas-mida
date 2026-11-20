// LF-1771 — detalhe do processo de imobiliário em separadores: quais existem
// (os vazios escondem-se, André 18/11), qual abre, os contadores e «O que falta».
//
// Mutações experimentadas (cada uma deixa um teste vermelho):
// • em `reachedStage`, usar só `process.stage` em vez de `furthestStageIndex`
//   → «um processo fechado depois do marketing mantém o Marketing»;
// • `OFFERS_STAGE` de volta a «Propostas Recebidas» → «Propostas com o anúncio»
//   (t41 a1 MED: as propostas abrem em «Anúncio do Imóvel», offersBlockReason);
// • em `pendingCounts`, contar `missing_required` sem a etapa dos documentos
//   → «antes da Requisição de Documentos não há documentos em falta»;
// • em `summaryTiles`, devolver o separador mesmo escondido
//   → «um número cujo separador está escondido não leva a lado nenhum».
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
    RE_DETAIL_TABS,
    availableReDetailTabs,
    reachedStage,
    pendingCounts,
    tabBadges,
    summaryTiles,
    stageProgress,
    tabForOwnerSection,
    tabFromSearch,
    urlWithTab,
} from '../../resources/js/lib/realEstateDetailTabs.js';

const STAGES = [
    'Novo', 'Consentimento RGPD', 'Angariação do Imóvel', 'Requisição de Documentos do Imóvel',
    'Marketing do Imóvel', 'Anúncio do Imóvel', 'Propostas Recebidas', 'CPCV',
    'Processo em Análise de Crédito', 'Escriturado',
];

test('a ordem é a da demo aprovada', () => {
    assert.deepEqual(RE_DETAIL_TABS.map((t) => t.id), ['resumo', 'proprietario', 'imovel', 'marketing', 'propostas', 'comunicacoes', 'notas']);
});

test('num processo novo só há Resumo, Proprietário, Imóvel e Notas (os vazios escondem-se)', () => {
    assert.deepEqual(availableReDetailTabs({ stage: 'Novo' }, STAGES), ['resumo', 'proprietario', 'imovel', 'notas']);
});

test('Marketing aparece na etapa «Marketing do Imóvel»; Propostas com o anúncio (as propostas abrem em «Anúncio do Imóvel», como no servidor)', () => {
    assert.deepEqual(availableReDetailTabs({ stage: 'Marketing do Imóvel' }, STAGES), ['resumo', 'proprietario', 'imovel', 'marketing', 'notas']);
    assert.deepEqual(availableReDetailTabs({ stage: 'Anúncio do Imóvel' }, STAGES), ['resumo', 'proprietario', 'imovel', 'marketing', 'propostas', 'notas']);
    assert.deepEqual(availableReDetailTabs({ stage: 'CPCV' }, STAGES), ['resumo', 'proprietario', 'imovel', 'marketing', 'propostas', 'notas']);
});

test('uma proposta registada antes da etapa já mostra Propostas e CPCV', () => {
    const tabs = availableReDetailTabs({ stage: 'Marketing do Imóvel', offers: { items: [{ id: 1 }] } }, STAGES);
    assert.ok(tabs.includes('propostas'));
});

test('um processo fechado depois do marketing mantém o Marketing (e só ganha Propostas se chegou ao anúncio)', () => {
    const p = { stage: 'Recusado', stage_history: [{ from: 'Requisição de Documentos do Imóvel', to: 'Marketing do Imóvel' }, { from: 'Marketing do Imóvel', to: 'Recusado' }] };
    assert.ok(reachedStage(p, 'Marketing do Imóvel', STAGES));
    assert.ok(availableReDetailTabs(p, STAGES).includes('marketing'));
    assert.ok(!availableReDetailTabs(p, STAGES).includes('propostas'));
    const advertised = { stage: 'Recusado', stage_history: [{ from: 'Marketing do Imóvel', to: 'Anúncio do Imóvel' }, { from: 'Anúncio do Imóvel', to: 'Recusado' }] };
    assert.ok(availableReDetailTabs(advertised, STAGES).includes('propostas'));
});

test('Comunicações só com conversa para mostrar', () => {
    assert.ok(!availableReDetailTabs({ stage: 'Novo' }, STAGES).includes('comunicacoes'));
    assert.ok(availableReDetailTabs({ stage: 'Novo' }, STAGES, { communications: true }).includes('comunicacoes'));
});

test('?tab= de um separador escondido cai no Resumo', () => {
    const tabs = availableReDetailTabs({ stage: 'Novo' }, STAGES);
    assert.equal(tabFromSearch('?tab=propostas', tabs), 'resumo');
    assert.equal(tabFromSearch('?tab=imovel', tabs), 'imovel');
    assert.equal(urlWithTab('https://x.test/p/1?from=stage&tab=imovel', 'resumo', tabs), 'https://x.test/p/1?from=stage');
});

test('antes da Requisição de Documentos não há documentos em falta', () => {
    const p = { stage: 'Angariação do Imóvel', property_documents_round: { missing_required: 3 } };
    assert.equal(pendingCounts(p, STAGES).missingPropertyDocs, 0);
    assert.equal(pendingCounts({ ...p, stage: 'Requisição de Documentos do Imóvel' }, STAGES).missingPropertyDocs, 3);
});

test('os contadores só contam o que pede uma ação (nada de «6/6»)', () => {
    const p = {
        stage: 'Propostas Recebidas',
        property_documents_round: { missing_required: 0 },
        contract: { request: { awaiting: true } },
        offers: { items: [{}, {}], awaiting_registration: 2, live_count: 1 },
    };
    assert.deepEqual(tabBadges(p, STAGES), { proprietario: 1, imovel: 0, propostas: 2 });
    assert.deepEqual(tabBadges({ stage: 'Novo' }, STAGES), { proprietario: 0, imovel: 0, propostas: 0 });
});

test('«O que falta»: quatro números, cada um com o seu separador', () => {
    const p = { stage: 'Propostas Recebidas', property_documents_round: { missing_required: 1 }, offers: { items: [{}], awaiting_registration: 0, live_count: 1 } };
    const tabs = availableReDetailTabs(p, STAGES);
    assert.deepEqual(summaryTiles(p, STAGES, tabs).map((t) => [t.id, t.value, t.tab]), [
        ['docs', 1, 'imovel'], ['contract', 0, 'proprietario'], ['register', 0, 'propostas'], ['live', 1, 'propostas'],
    ]);
});

test('um número cujo separador está escondido não leva a lado nenhum', () => {
    const p = { stage: 'Novo' };
    const tiles = summaryTiles(p, STAGES, availableReDetailTabs(p, STAGES));
    assert.equal(tiles.find((t) => t.id === 'live').tab, null);
});

test('«Etapa N de 10»; uma etapa terminal fica sem número', () => {
    assert.deepEqual(stageProgress('Anúncio do Imóvel', STAGES), { label: 'Anúncio do Imóvel', step: 6, total: 10 });
    assert.equal(stageProgress('Recusado', STAGES).step, null);
});

test('a faixa RGPD/contrato do Resumo leva ao Proprietário', () => {
    const tabs = availableReDetailTabs({ stage: 'Novo' }, STAGES);
    assert.equal(tabForOwnerSection('rgpd', tabs), 'proprietario');
    assert.equal(tabForOwnerSection('contract', tabs), 'proprietario');
    assert.equal(tabForOwnerSection('outra', tabs), null);
});

// A página usa o lib, e cada cartão vive num único separador (nenhum ficou
// fora dos painéis, nenhum ficou duplicado).
test('Detail.jsx põe cada cartão dentro de um separador, uma vez', () => {
    const src = readFileSync(fileURLToPath(new URL('../../resources/js/Pages/RealEstateProcesses/Detail.jsx', import.meta.url)), 'utf8');
    const body = src.slice(src.indexOf('<Tabs value={activeTab}'), src.indexOf('</Tabs>'));
    for (const card of ['OwnerCard', 'ClientDocumentsCard', 'HouseCard', 'PropertyDocumentsCard', 'MarketingCard', 'AdvertisingCard', 'CampaignsCard', 'FlyersCard', 'SocialPostsCard', 'OffersCard', 'CpcvCard', 'CreditAnalysisCard', 'TeamWhatsAppPanel', 'NotesCard', 'RemindersCard', 'StageHistoryCard', 'StatusBand', 'PendingSideCard', 'StageCard', 'AutoAdvanceBand']) {
        assert.equal(body.split(`<${card} `).length - 1, 1, card);
        assert.equal(src.split(`<${card} `).length - 1, 1, `${card} fora dos separadores`);
    }
    assert.match(src, /availableReDetailTabs\(process, stages/);
    assert.match(src, /forceMount/);
});
