// LF-100244 (F5) — os ecrãs de propostas quando o imóvel NÃO tem preço.
//
// A regra da F4 (LF-100243/LF-100295) é «0 = sem preço»: `houses.price` é NOT
// NULL e 0 é a única forma que a ausência tem de ser guardada, por isso o site
// escreve «Sob consulta». Os três ecrãs novos da F5 formatavam o número cru e
// mostravam «Preço pedido: 0,00 €»:
//   1. a página pública onde o comprador faz a proposta (Public/RealEstateOffer);
//   2. a página pública onde o proprietário escolhe (Public/RealEstateOfferChoice);
//   3. o cartão de propostas do consultor (OffersCard).
//
// O servidor passou a mandar null, mas cada ecrã é testado com o 0 CRU (a forma
// que o servidor mandava antes, e que os snapshots antigos ainda guardam), para
// que a defesa do ecrã não dependa só do servidor.
//
// CONTROLO POSITIVO: cada ecrã é também renderizado com um preço real, 250000
// (6 dígitos) e 1500 (4 dígitos — o `Intl` pt-PT não agrupa 4 dígitos, o
// `formatEuros` agrupa, e é esse o formato que o resto do ecrã e o servidor
// usam). Um ecrã que nunca mostrasse preço passaria nas asserções negativas.
//
// Correr: `node tests/js/realEstateOfferMissingPrice.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';
import { formatAskingPrice, hasPrice } from '../../resources/js/lib/realEstateProcess.js';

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

const NB = ' ';
/** «0,00 €» como VALOR — não o fim de «250 000,00 €» (aí vem depois de um dígito). */
const zeroEuros = /(?<!\d)0,00[\s ]*€/;

const OfferPage = await loadPage('Public/RealEstateOffer.jsx');
const ChoicePage = await loadPage('Public/RealEstateOfferChoice.jsx');
const OffersCard = await loadPage('../Components/RealEstateProcesses/OffersCard.jsx');

// ------------------------------------------------------------ o helper
test('formatAskingPrice: 0 e ausências → fallback; preços reais no formato de formatEuros', () => {
    assert.strictEqual(formatAskingPrice(250000), `250${NB}000,00${NB}€`);
    assert.strictEqual(formatAskingPrice(1500), `1${NB}500,00${NB}€`);
    for (const v of [0, '0.00', null, undefined, '', 'lixo']) {
        assert.strictEqual(formatAskingPrice(v, null), null, `valor ${JSON.stringify(v)}`);
        assert.strictEqual(hasPrice(v), false, `hasPrice(${JSON.stringify(v)})`);
    }
    assert.strictEqual(formatAskingPrice(0), '—');
});

// ------------------------------------------------ 1. proposta pública
const property = (asking_price) => ({
    label: 'Moradia T3', city: 'Faro', property_type: 'moradia', bedrooms: 3, bathrooms: 2, area: 180, asking_price,
});
const renderOffer = (asking_price) => renderPage(OfferPage, { state: 'open', justSent: false, token: 't', property: property(asking_price) });

test('proposta pública: preço 250000 → linha «Preço pedido 250 000,00 €» (controlo)', () => {
    const html = renderOffer(250000);
    assert.ok(html.includes(`250${NB}000,00${NB}€`), 'o preço real não saiu');
    assert.ok(plain(html).includes('Preço pedido 250 000,00 €'), plain(html).slice(0, 400));
});

test('proposta pública: preço 1500 → «1 500,00 €» agrupado', () => {
    assert.ok(renderOffer(1500).includes(`1${NB}500,00${NB}€`));
});

test('proposta pública: preço 0 → sem linha «Preço pedido» e sem 0,00 €', () => {
    for (const v of [0, '0.00', null]) {
        const html = renderOffer(v);
        assert.ok(plain(html).includes('Tipologia moradia'), 'a ficha do imóvel tem de continuar a sair');
        assert.ok(!plain(html).includes('Preço pedido'), `saiu «Preço pedido» com ${JSON.stringify(v)}`);
        assert.ok(!zeroEuros.test(html), `saiu 0,00 € com ${JSON.stringify(v)}`);
    }
});

// ------------------------------------------ 2. escolha do proprietário
const choiceOffers = [
    { id: 1, amount: 240000, buyer_name: 'Comprador A', received_at: null, wants_our_credit: true, selectable: true },
];
const renderChoice = (askingPrice, askingPriceNow = askingPrice) => renderPage(ChoicePage, {
    state: 'pending', token: 't', ownerName: 'Dono', propertyLabel: 'Moradia T3', propertyCity: 'Faro', sentAt: null,
    askingPrice, askingPriceNow, offers: choiceOffers, chosenOfferId: null, chosenAt: null, newOffersSinceSent: 0, registerUrl: '#',
});

test('escolha: preço 250000 → «Preço pedido: 250 000,00 €» e diferença (controlo)', () => {
    const text = plain(renderChoice(250000));
    assert.ok(text.includes('Preço pedido: 250 000,00 €'), text.slice(0, 600));
    assert.ok(text.includes('face ao preço pedido'), 'a diferença tem de sair com preço');
});

test('escolha: preço 1500 → «1 500,00 €» agrupado', () => {
    assert.ok(renderChoice(1500).includes(`1${NB}500,00${NB}€`));
});

test('escolha: preço 0 → sem «Preço pedido», sem diferença, sem «era 0,00 €»', () => {
    for (const [a, now] of [[0, 0], ['0.00', 0], [0, 250000]]) {
        const html = renderChoice(a, now);
        const text = plain(html);
        assert.ok(text.includes('240 000,00 €'), 'a proposta tem de continuar a sair');
        assert.ok(!text.includes('Preço pedido:'), `saiu «Preço pedido:» com ${a}/${now}`);
        assert.ok(!text.includes('mudou desde'), `saiu o aviso de mudança com ${a}/${now}`);
        assert.ok(!text.includes('face ao preço pedido'), `saiu uma diferença com ${a}/${now}`);
        assert.ok(!zeroEuros.test(html), `saiu 0,00 € com ${a}/${now}`);
    }
});

// ------------------------------------------------- 3. cartão do consultor
const cardProcess = (asking_price, asking_price_formatted, change = null) => ({
    id: 7,
    offers: {
        asking_price,
        asking_price_formatted,
        items: [{
            id: 1, amount: 240000, amount_formatted: '240 000,00 €', buyer_name: 'Comprador A', status: 'registada',
            status_label: 'Registada', source_label: 'Link público', awaits_registration: false,
            difference: null, difference_formatted: null, asking_price_change: change,
        }],
        awaiting_registration: 0, live_count: 1, register_url: '#', link: null,
    },
});
const renderCard = (...args) => renderPage(OffersCard, { process: cardProcess(...args), canManage: false });

test('cartão: preço 250000 → «Preço pedido: 250 000,00 €» (controlo)', () => {
    const text = plain(renderCard(250000, '250 000,00 €'));
    assert.ok(text.includes('Preço pedido: 250 000,00 €'), text.slice(0, 600));
    assert.ok(!text.includes('não tem preço pedido registado'));
});

test('cartão: preço 1500 → «1 500,00 €» agrupado', () => {
    assert.ok(renderCard(1500, '1 500,00 €').includes(`1${NB}500,00${NB}€`));
});

test('cartão: preço 0 (mesmo com o «0,00 €» antigo do servidor) → aviso de sem preço', () => {
    const html = renderCard(0, '0,00 €', { before: 0, after: 250000 });
    const text = plain(html);
    assert.ok(text.includes('240 000,00 €'), 'a proposta tem de continuar a sair');
    assert.ok(text.includes('não tem preço pedido registado'), 'o aviso de sem preço não saiu');
    assert.ok(!text.includes('Preço pedido:'), 'saiu «Preço pedido:» com 0');
    assert.ok(!text.includes('O preço pedido era'), 'saiu «era 0,00 €»');
    assert.ok(!zeroEuros.test(html), 'saiu 0,00 €');
});

console.log(`\n${passed} ok, ${failed} falhados`);
if (failed) process.exit(1);
