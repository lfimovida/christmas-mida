// LF-100244 (F5) — the offers, CPCV and credit cards before their stage, and
// the buyer's page after sending (dev rehearsal, Ricardo 28/09/2026).
//
// 1. The three F5 cards opened on any stage — a process in «Novo» showed
//    «Criar link de propostas», an empty CPCV and the credit routes. They now
//    follow the F2–F4 rule: collapsed until the process reaches their stage,
//    unless there is already work in them (offers, a deal, a credit route).
// 2. Before «Anúncio do Imóvel» the server refuses every offer write; the card
//    shows its `locked_reason` and none of the create/send buttons.
// 3. The public offer page, once sent, shows the confirmation INSTEAD of an
//    empty form (it stayed by the button with the form wiped).
//
// Run: `node tests/js/realEstateF5CardsByStage.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

let passed = 0;
let failed = 0;
function test(name, fn) {
    try {
        fn();
        passed++;
        console.log('  ok -', name);
    } catch (e) {
        failed++;
        console.log('  FAIL -', name, '\n        ', e.message.split('\n').slice(0, 4).join('\n         '));
    }
}

const OffersCard = await loadPage('../Components/RealEstateProcesses/OffersCard.jsx');
const CpcvCard = await loadPage('../Components/RealEstateProcesses/CpcvCard.jsx');
const CreditCard = await loadPage('../Components/RealEstateProcesses/CreditAnalysisCard.jsx');
const OfferPage = await loadPage('Public/RealEstateOffer.jsx');

const constants = {
    advertisingStage: 'Anúncio do Imóvel',
    stages: ['Novo', 'Consentimento RGPD', 'Angariação do Imóvel', 'Requisição de Documentos do Imóvel', 'Marketing do Imóvel',
        'Anúncio do Imóvel', 'Propostas Recebidas', 'CPCV', 'Processo em Análise de Crédito', 'Escriturado'],
};
const LOCK = 'As propostas de compra só abrem quando o processo chegar a «Anúncio do Imóvel».';
const offer = { id: 1, amount: 240000, amount_formatted: '240 000,00 €', buyer_name: 'Comprador A', status: 'registada', status_label: 'Registada', source: 'consultor' };

const proc = (stage, extra = {}) => ({
    id: 7, stage,
    offers: { asking_price: 250000, items: [], link: null, choice: null, register_url: '#', locked_reason: null, ...(extra.offers || {}) },
    cpcv: { clauses: [], deal: null, signed: null, generated: null, ...(extra.cpcv || {}) },
    credit: { mode: null, proposal: null, modes: [], mode_labels: {}, ...(extra.credit || {}) },
});

const offersHtml = (p) => plain(renderPage(OffersCard, { process: p, constants, canManage: true }));
const cpcvHtml = (p) => plain(renderPage(CpcvCard, { process: p, constants, canManage: true }));
const creditHtml = (p) => plain(renderPage(CreditCard, { process: p, constants, canManage: true }));

// ------------------------------------------------ 1. collapsed until the stage
test('propostas: em «Novo» o cartão começa recolhido (só o título)', () => {
    const text = offersHtml(proc('Novo'));
    assert.ok(text.includes('Propostas para este processo'), text);
    assert.ok(!text.includes('Criar link de propostas'), 'abriu antes da etapa: ' + text.slice(0, 300));
    assert.ok(!text.includes('Preço pedido'), text.slice(0, 300));
});

test('propostas: em «Anúncio do Imóvel» o cartão começa aberto (controlo)', () => {
    const text = offersHtml(proc('Anúncio do Imóvel'));
    assert.ok(text.includes('Criar link de propostas'), text.slice(0, 400));
});

test('propostas: já com propostas abre mesmo antes da etapa (trabalho à vista)', () => {
    const text = offersHtml(proc('Marketing do Imóvel', { offers: { items: [offer], locked_reason: LOCK } }));
    assert.ok(text.includes('Comprador A'), text.slice(0, 400));
});

test('CPCV: em «Anúncio do Imóvel» recolhido; em «CPCV» aberto; com negócio aberto', () => {
    assert.ok(!cpcvHtml(proc('Anúncio do Imóvel')).includes('Cláusulas acrescentadas por ti'));
    assert.ok(cpcvHtml(proc('CPCV')).includes('Cláusulas acrescentadas por ti'));
    const deal = { buyer_name: 'Ana', amount: 230000, status: 'aceite' };
    assert.ok(cpcvHtml(proc('Propostas Recebidas', { cpcv: { deal } })).includes('Cláusulas acrescentadas por ti'));
});

test('crédito: em «Novo» recolhido; na etapa de crédito aberto; com via escolhida aberto', () => {
    assert.ok(!creditHtml(proc('Novo')).includes('O crédito é tratado onde?'));
    assert.ok(creditHtml(proc('Processo em Análise de Crédito')).includes('O crédito é tratado onde?'));
    assert.ok(creditHtml(proc('CPCV', { credit: { mode: 'connosco' } })).includes('O crédito é tratado onde?'));
});

// ------------------------------------------------ 2. locked before the listing
test('propostas bloqueadas: mostra o motivo e nenhum botão de criar/enviar', () => {
    const text = offersHtml(proc('Marketing do Imóvel', { offers: { items: [offer], locked_reason: LOCK } }));
    assert.ok(text.includes(LOCK), text.slice(0, 500));
    for (const label of ['Registar proposta à mão', 'Enviar a proprietário', 'Criar link de propostas', 'Aceitar']) {
        assert.ok(!text.includes(label), `saiu «${label}» com o cartão bloqueado`);
    }
    assert.ok(text.includes('Recusar'), 'recusar continua disponível (limpeza)');
});

// ------------------------------------------------ 3. buyer page after sending
const property = { label: 'Rua X', city: 'Porto', property_type: 'T2', area: 90, asking_price: 250000 };

test('proposta pública: depois de enviar, confirmação no lugar do formulário', () => {
    const text = plain(renderPage(OfferPage, { state: 'open', justSent: true, token: 't', property }));
    assert.ok(text.includes('Recebemos a tua proposta'), text.slice(0, 300));
    assert.ok(text.includes('Fazer outra proposta'), text.slice(0, 500));
    assert.ok(!text.includes('Enviar proposta'), 'o formulário continuou por baixo da confirmação');
});

test('proposta pública: antes de enviar, o formulário (controlo)', () => {
    const text = plain(renderPage(OfferPage, { state: 'open', justSent: false, token: 't', property }));
    assert.ok(text.includes('Enviar proposta'), text.slice(0, 300));
    assert.ok(!text.includes('Recebemos a tua proposta'));
});

// ------------------------------------------------ 4. CPCV print in a new tab
// Like the flyer: the print page opens in its own tab and has no «Voltar ao
// processo» (in a new tab it would open the process a second time).
const CpcvPrint = await loadPage('RealEstateProcesses/CpcvPrint.jsx');

test('CPCV: «Ver CPCV / Imprimir» abre numa tab nova', () => {
    const html = renderPage(CpcvCard, { process: proc('CPCV', { cpcv: { print_url: '/imprimir' } }), constants, canManage: true });
    const link = html.match(/<a[^>]*href="\/imprimir"[^>]*>/);
    assert.ok(link, 'o link não saiu');
    assert.ok(link[0].includes('target="_blank"'), link[0]);
    assert.ok(link[0].includes('noopener'), link[0]);
});

test('CPCV: a página de impressão não tem «Voltar ao processo»', () => {
    const text = plain(renderPage(CpcvPrint, { process: { number: 'LFI.09.001' }, sections: [], clauses: [], changes_since_snapshot: [] }));
    assert.ok(text.includes('Imprimir / guardar em PDF'), text.slice(0, 300));
    assert.ok(!text.includes('Voltar ao processo'), 'o botão continua lá');
});

// ------------------------------------------------ 4. «CPCV» stays manual (LF-100385)
const HINT = 'Quando o CPCV avançar, muda a etapa para «CPCV»';
const accepted = { ...offer, status: 'aceite', status_label: 'Aceite' };

test('propostas: com uma proposta aceite e o imóvel no site, sugere mudar para «CPCV»', () => {
    const text = offersHtml(proc('Propostas Recebidas', { offers: { items: [accepted], still_advertised: true } }));
    assert.ok(text.includes('Proposta aceite. ' + HINT), text.slice(0, 600));
});

test('propostas: sem proposta aceite, ou já fora do site, não sugere nada', () => {
    const none = offersHtml(proc('Propostas Recebidas', { offers: { items: [offer], still_advertised: true } }));
    assert.ok(!none.includes(HINT), 'sugeriu sem proposta aceite');
    const past = offersHtml(proc('CPCV', { offers: { items: [accepted], still_advertised: false } }));
    assert.ok(!past.includes(HINT), 'sugeriu depois de sair do site');
});

// Only an open link closes: without one the hint must not promise it.
test('propostas: a sugestão só fala do link de propostas quando há link', () => {
    const LINK = 'e o link de propostas fecha';
    const withLink = offersHtml(proc('Anúncio do Imóvel', { offers: { items: [accepted], still_advertised: true, link: { id: 3, url: '#', collecting: true } } }));
    assert.ok(withLink.includes('o imóvel sai do site ' + LINK), withLink.slice(0, 600));
    const noLink = offersHtml(proc('Anúncio do Imóvel', { offers: { items: [accepted], still_advertised: true } }));
    assert.ok(noLink.includes('o imóvel sai do site.'), noLink.slice(0, 600));
    assert.ok(!noLink.includes(LINK), 'prometeu fechar um link que não existe');
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exitCode = failed ? 1 : 0;
