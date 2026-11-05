// LF-100295 — o que as páginas públicas de imobiliário mostram quando um
// imóvel não tem preço nem área.
//
// PORQUE É QUE ESTE TESTE TEM DE RENDERIZAR A PÁGINA, e não chega testar a
// biblioteca: a correcção no modelo (`formatted_price` passa a `null` quando o
// preço é 0) só é segura porque as páginas deixaram de cair para a coluna crua.
// A cadeia antiga era `property.formatted_price || property.price`; com o
// acessor a devolver null, ela caía para `price`, que É `0` — falsy em
// JavaScript — e a página passaria a escrever um **`0` a seco**, pior do que o
// `0€` que se estava a corrigir. Esse desastre não aparece em nenhum teste da
// lib: aparece no HTML. Por isso é o HTML que se verifica aqui.
//
// CONTROLO POSITIVO: cada página é renderizada DUAS vezes — um imóvel por
// preencher e um imóvel real — porque uma página que nunca mostrasse preço
// nenhum passaria em todas as asserções negativas e não provaria nada.
//
// Correr: `node tests/js/propertyMissingPrice.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

// As páginas públicas lêem globais do browser (localStorage dos favoritos,
// window.location); um substituto inerte chega para renderizar.
globalThis.localStorage = { getItem: () => null, setItem() {}, removeItem() {} };
globalThis.window = {
    location: { origin: 'https://lfimovida.pt', href: 'https://lfimovida.pt/imobiliario', pathname: '/imobiliario' },
    localStorage: globalThis.localStorage,
    addEventListener() {},
    removeEventListener() {},
    scrollTo() {},
    innerWidth: 1280,
    devicePixelRatio: 1,
    screen: { deviceXDPI: 96, logicalXDPI: 96, width: 1280, height: 800 },
    navigator: { userAgent: 'node', platform: 'node' },
    document: undefined, // preenchido a seguir
};
// O mapa da ficha (leaflet) toca em document.documentElement.style ao carregar.
const stubElement = () => ({
    style: {}, classList: { add() {}, remove() {}, contains: () => false },
    appendChild() {}, removeChild() {}, setAttribute() {}, getAttribute: () => null,
    addEventListener() {}, removeEventListener() {},
});
globalThis.window.document = globalThis.document = {
    documentElement: stubElement(),
    body: stubElement(),
    head: stubElement(),
    createElement: stubElement,
    createTextNode: (text) => ({ textContent: text }),
    querySelector: () => null,
    querySelectorAll: () => [],
    getElementsByTagName: () => [],
    addEventListener() {},
    removeEventListener() {},
};
if (typeof globalThis.navigator === 'undefined') {
    globalThis.navigator = globalThis.window.navigator;
}

// O AuthenticatedLayout (lista do backoffice) usa useLayoutEffect; em SSR o
// React avisa uma vez por render e enterra as linhas do teste. É ruído do
// renderizador, não da página — qualquer outro erro continua a passar.
const realConsoleError = console.error;
console.error = (...args) => {
    if (typeof args[0] === 'string' && args[0].includes('useLayoutEffect does nothing on the server')) return;
    realConsoleError(...args);
};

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

// O <title> vive dentro do <Head> da Inertia, que o stub por omissão deita
// fora. Aqui ele rende o que recebe, para o título da ficha ser observável.
const INERTIA_STUB = `
import { createElement } from 'react';
export const router = { post() {}, get() {}, visit() {}, reload() {} };
export const usePage = () => ({ props: {
    errors: {},
    auth: { user: null },
    realEstateMediator: {
        entity: 'LF IMOVIDA', nif: '000000000', address: '', mapsUrl: '',
        email: 'imobiliario@example.test', phone: '912 000 000', phoneE164: '+351912000000',
        whatsapp: '351912000000', amiLicense: null, disclosure: '',
    },
    creditIntermediary: {
        entity: 'LIBERDADE FINANCEIRA, LDA', nif: '517750201',
        group: 'GRUPO LIBERDADE FINANCEIRA', bdpRegistrationNumber: '0007611',
        address: '', addressFull: '', lenders: [], lendersSentence: '',
    },
} });
export const Link = ({ href, children }) => createElement('a', { href: href ?? '#' }, children);
export const Head = ({ children }) => createElement('div', { 'data-head': 'true' }, children);
export const useForm = (data) => ({ data, setData() {}, post() {}, get() {}, processing: false, errors: {} });
`;

/** O imóvel tal como o servidor o entrega depois da correcção: sem valor formatado. */
const unpriced = {
    id: 12,
    title: 'Terreno em Tavira',
    listing_type: 'buy',
    location: 'Tavira',
    city: 'Tavira',
    property_type: 'terreno',
    // A coluna crua CONTINUA a chegar às páginas a 0 — é o que a base guarda.
    // Se alguma voltar a lê-la como alternativa, é aqui que se vê.
    price: '0.00',
    area: '0.00',
    lot_size: '0.00',
    formatted_price: null,
    formatted_area: null,
    formatted_lot_size: null,
    // Quartos/casas de banho a valores reais DE PROPÓSITO: um terreno tem 0
    // quartos e essa é outra conversa (LF-100243, a linha «0 quartos»). Aqui
    // interessa isolar o preço e a área — com zeros também nestes campos, a
    // asserção do «0 a seco» disparava por um defeito que não é o deste card.
    bedrooms: 3,
    bathrooms: 2,
    images: [],
    is_highlighted: false,
};

/** O controlo positivo: um imóvel com tudo preenchido. */
const priced = {
    ...unpriced,
    id: 13,
    title: 'Moradia em Faro',
    location: 'Faro',
    city: 'Faro',
    property_type: 'moradia',
    price: '315000.00',
    area: '180.00',
    lot_size: '500.00',
    formatted_price: '315.000€',
    formatted_area: '180 m²',
    formatted_lot_size: '500 m²',
    bedrooms: 3,
    bathrooms: 2,
};

const settings = { is_simplified_mode: false, hero_text: 'Encontre a sua casa' };

/**
 * Um zero que seja VALOR, e não o último algarismo de outro número: o índice
 * tem um filtro com «150.000€ - 250.000€», e um `includes('0€')` acusava-o.
 * Daí o lookbehind — o 0 não pode vir depois de um dígito ou de um separador
 * de milhares.
 */
const zeroPrice = /(?<![\d.,])0\s*€/;
const zeroArea = /(?<![\d.,])0\s*m²/;

/**
 * O que a meia-correcção produziria: a cadeia cai para a coluna crua e sai o
 * seu valor nu — «0», ou «0.00» como o Laravel serializa um `decimal:2`.
 * Nenhum `includes('0€')` o apanharia, e é pior do que o «0€» de origem.
 */
function assertNoRawZero(text, where) {
    const hit = /(^|[\s>|])(0|0[.,]00)([\s<|]|$)/.exec(text);
    assert.ok(!hit, `${where}: saiu a coluna crua a zero («${hit && hit[0].trim()}»)`);
}

/**
 * Quantas estatísticas de área a página desenhou. O `HouseIcon` é o único SVG
 * com esta largura, por isso contá-lo conta as linhas de área.
 *
 * Sem esta contagem, a guarda da área podia ser revertida e o teste continuava
 * verde: o `<span>` ficaria simplesmente vazio, sem «0 m²» e sem zero cru —
 * mas com o ícone de casa órfão ao lado de nada. Um mutante sobreviveu assim
 * antes de este contador existir.
 */
function areaStats(html) {
    return (html.match(/width="18\.162"/g) || []).length;
}

function assertNoZeroValues(text, where) {
    assert.ok(!zeroPrice.test(text), `${where}: ainda mostra um preço de 0€`);
    assert.ok(!zeroArea.test(text), `${where}: ainda mostra uma área de 0 m²`);
    assertNoRawZero(text, where);
}

const RealEstate = await loadPage('RealEstate.jsx', { inertiaStub: INERTIA_STUB });
const PropertyDetails = await loadPage('PropertyDetails.jsx', { inertiaStub: INERTIA_STUB });
const Favorites = await loadPage('Favorites.jsx', { inertiaStub: INERTIA_STUB });

// --------------------------------------------------------- o índice público

test('índice: um imóvel sem preço lista «Sob consulta», não «0€» nem «0»', () => {
    const html = renderPage(RealEstate, { settings, statistics: [], houses: [unpriced] });
    const text = plain(html);
    assert.ok(text.includes('Sob consulta'), 'não escreveu «Sob consulta»');
    assertNoZeroValues(text, 'índice');
    assert.strictEqual(areaStats(html), 0, 'deixou o ícone da área sem área ao lado');
});

test('índice (controlo positivo): um imóvel com preço continua a mostrar preço e área', () => {
    const html = renderPage(RealEstate, { settings, statistics: [], houses: [priced] });
    const text = plain(html);
    assert.ok(text.includes('315.000€'), 'perdeu o preço real');
    assert.ok(text.includes('180 m²'), 'perdeu a área real');
    assert.ok(!text.includes('Sob consulta'), 'escreveu «Sob consulta» num imóvel com preço');
    assert.ok(areaStats(html) > 0, 'o contador de estatísticas de área nunca vê nenhuma — seria vazio');
});

// ----------------------------------------------------------- a ficha pública

test('ficha: preço em destaque diz «Sob consulta» e a área desaparece', () => {
    const html = renderPage(PropertyDetails, { property: unpriced });
    const text = plain(html);
    assert.ok(text.includes('Sob consulta'), 'não escreveu «Sob consulta»');
    assertNoZeroValues(text, 'ficha');
    assert.strictEqual(areaStats(html), 0, 'deixou o ícone da área sem área ao lado');
    // Os literais inventados que aqui estavam: uma área falsa é pior que um 0.
    assert.ok(!text.includes('108 m²'), 'inventou a área «108 m²»');
    assert.ok(!text.includes('220 m²'), 'inventou o lote «220 m²»');
});

test('ficha: o título da página perde o segmento do preço, não ganha «- 0€»', () => {
    const html = renderPage(PropertyDetails, { property: unpriced });
    const title = /<title[^>]*>([\s\S]*?)<\/title>/.exec(html)?.[1];
    assert.ok(title, 'a página não renderizou <title> nenhum — a asserção seria vazia');
    assert.strictEqual(title, 'terreno em Tavira');
});

test('ficha (controlo positivo): com preço, o título volta a trazê-lo', () => {
    const html = renderPage(PropertyDetails, { property: priced });
    const title = /<title[^>]*>([\s\S]*?)<\/title>/.exec(html)?.[1];
    assert.strictEqual(title, 'moradia em Faro - 315.000€');
});

test('ficha (controlo positivo): preço, área e lote reais aparecem', () => {
    const html = renderPage(PropertyDetails, { property: priced });
    const text = plain(html);
    assert.ok(text.includes('315.000€'), 'perdeu o preço real');
    assert.ok(text.includes('180 m²'), 'perdeu a área real');
    assert.ok(!text.includes('Sob consulta'), 'escreveu «Sob consulta» num imóvel com preço');
    assert.ok(areaStats(html) > 0, 'o contador de estatísticas de área nunca vê nenhuma — seria vazio');
});

// -------------------------------------------------------------- os favoritos

test('favoritos: mesma regra que o índice', () => {
    const html = renderPage(Favorites, { houses: [unpriced] });
    const text = plain(html);
    assert.ok(text.includes('Sob consulta'), 'não escreveu «Sob consulta»');
    assertNoZeroValues(text, 'favoritos');
    assert.strictEqual(areaStats(html), 0, 'deixou o ícone da área sem área ao lado');
});

test('favoritos (controlo positivo): um imóvel com preço mostra-o', () => {
    const html = renderPage(Favorites, { houses: [priced] });
    const text = plain(html);
    assert.ok(text.includes('315.000€'), 'perdeu o preço real');
    assert.ok(text.includes('180 m²'), 'perdeu a área real');
    assert.ok(areaStats(html) > 0, 'o contador de estatísticas de área nunca vê nenhuma — seria vazio');
});

// ------------------------- as medidas inventadas da ficha (o «quarto caminho»)
//
// Todos os campos de `propertyDetails` tinham um literal do outro lado do `||`
// e, como 0 e null são ambos falsy, um imóvel por preencher não saía vazio:
// saía com as medidas de outra casa. Um terreno com 0 quartos era anunciado
// com «3 quartos» e «108 m²». Corrigir só os acessores transformava o «0 m²»
// num confiante «108 m²» — pior, porque deixa de se ver que falta o dado.
//
// (`yearBuilt` e `energyRating` também tinham literais — 2012 e «B» — mas hoje
// nenhum sítio da página os desenha, por isso não há HTML onde os observar. O
// valor foi tornado honesto na mesma; aqui fica o registo de que a asserção
// não existe porque seria vazia, não porque o campo está seguro.)

/**
 * O número que ficou ao lado de um ícone. Cada ícone de PropertyIcons tem uma
 * largura própria, por isso serve de âncora; o `d` dos SVG é comprido, daí
 * procurar-se o primeiro <span> DEPOIS do ícone em vez de uma janela fixa.
 */
function statBesideIcon(html, iconWidth) {
    const at = html.indexOf(`width="${iconWidth}"`);
    if (at === -1) return null;
    const m = /<span[^>]*>(\d+)<\/span>/.exec(html.slice(at));
    return m && Number(m[1]);
}

/** Um terreno como o consultor o grava: sem descrição, sem quartos, sem nada. */
const emptyPlot = { ...unpriced, bedrooms: 0, bathrooms: 0, description: null };

// A asserção era `=== 0`: provava que o literal `|| 3` tinha morrido, mas
// aceitava o «0 quartos» que a LF-100301 veio dizer ser ele próprio uma
// afirmação falsa. Agora a estatística desaparece, e o `null` do
// `statBesideIcon` é a forma de o dizer sem aceitar o 0 de volta. O caso de
// fundo — «não é anunciado com 3» — continua coberto, e mais apertado.
test('ficha: um terreno com 0 quartos não é anunciado com 3 nem com 0', () => {
    const html = renderPage(PropertyDetails, { property: emptyPlot });
    assert.strictEqual(statBesideIcon(html, '20.077'), null, 'desenhou uma estatística de quartos');
    assert.strictEqual(statBesideIcon(html, '19.767'), null, 'desenhou uma estatística de casas de banho');
});

test('ficha (controlo positivo): os quartos reais continuam a aparecer', () => {
    const html = renderPage(PropertyDetails, { property: priced });
    assert.strictEqual(statBesideIcon(html, '20.077'), 3);
    assert.strictEqual(statBesideIcon(html, '19.767'), 2);
});

test('ficha: sem descrição, a página não afirma «moradia T3»', () => {
    const text = plain(renderPage(PropertyDetails, { property: emptyPlot }));
    assert.ok(!text.includes('moradia T3'), 'continuou a inventar a tipologia');
    assert.ok(!text.includes('108 m²'), 'continuou a inventar a área');
    assert.ok(text.includes('terreno em Tavira. Contacte-nos'), `descrição automática inesperada: ${text.slice(0, 400)}`);
});

test('ficha (controlo positivo): uma descrição escrita à mão é respeitada', () => {
    const text = plain(renderPage(PropertyDetails, { property: { ...emptyPlot, description: 'Terreno urbano com viabilidade de construção.' } }));
    assert.ok(text.includes('Terreno urbano com viabilidade de construção.'), 'engoliu a descrição real');
    assert.ok(!text.includes('Contacte-nos para mais informações'), 'sobrepôs a descrição real com a automática');
});

// ------------------------------------- a lista do backoffice (Gestão de Imóveis)
//
// Aqui a audiência é interna, e o consumo era `{house.formatted_price}` SEM
// alternativa nenhuma: com o acessor a devolver null a célula ficava em branco,
// indistinguível de um preço que não carregou. Daí a palavra do backoffice
// («Não definido»), e não o «Sob consulta» do site público.

const AdminHouses = await loadPage('Admin/Houses/Index.jsx', { inertiaStub: INERTIA_STUB });

const adminAuth = { user: { id: 1, name: 'Gestor', roles: [{ name: 'RealEstateManager' }] } };
const adminHouse = (house) => ({ auth: adminAuth, houses: [house], agents: [] });

test('backoffice: um imóvel sem preço diz «Preço não definido», não fica em branco', () => {
    const text = plain(renderPage(AdminHouses, adminHouse({
        ...unpriced, is_active: true, status: 'approved', created_at: '2026-09-23 10:00:00',
    })));
    assert.ok(text.includes('Preço não definido'), 'a célula do preço ficou muda');
    assertNoZeroValues(text, 'backoffice');
});

test('backoffice (controlo positivo): com preço, mostra o preço e não a nota', () => {
    const text = plain(renderPage(AdminHouses, adminHouse({
        ...priced, is_active: true, status: 'approved', created_at: '2026-09-23 10:00:00',
    })));
    assert.ok(text.includes('315.000€'), 'perdeu o preço real');
    assert.ok(!text.includes('Preço não definido'), 'marcou como por definir um imóvel com preço');
});

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) process.exit(1);
