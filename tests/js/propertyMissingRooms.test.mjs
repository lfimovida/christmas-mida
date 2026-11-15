// LF-100301 — «0 quartos» é uma afirmação, e por isso a estatística desaparece.
//
// PORQUE É QUE ESTE TESTE RENDERIZA AS PÁGINAS, e não chega testar a lib:
// o `roomCountLabel` sozinho não prova nada sobre o que o comprador vê. O
// defeito deste card é de RENDERIZAÇÃO — o estado a zero e o estado preenchido
// saíam do mesmo `<span>`, com o mesmo estilo, na mesma posição, e nada na
// apresentação os distinguia. Um teste da lib passaria com as páginas
// intactas. É o HTML que se verifica aqui, nas QUATRO superfícies que
// desenham a linha: ficha, índice, favoritos e a lista do backoffice.
//
// CONTROLO POSITIVO, obrigatório: cada superfície é renderizada DUAS vezes,
// com um imóvel por preencher e com um imóvel real. Sem isso, uma função que
// escondesse TUDO passava em todas as asserções negativas e não provava nada —
// que é exactamente o mutante que esta correcção corre o risco de introduzir.
//
// O IMÓVEL DE CONTROLO É UM APARTAMENTO, não um terreno, e com preço e área
// preenchidos. Os dois pormenores são deliberados: é no apartamento que a
// afirmação «0 quartos» é falsa (no terreno é uma coincidência verdadeira), e
// com preço e área presentes o teste falha pelo defeito deste card e não pelo
// da LF-100295.
//
// Correr: `node tests/js/propertyMissingRooms.test.mjs`.
import assert from 'node:assert';
import { loadPage, renderPage, plain } from './renderPage.mjs';

// As páginas públicas lêem globais do browser; um substituto inerte chega.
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
    document: undefined,
};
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

// Ruído do renderizador em SSR, não das páginas.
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

/**
 * O apartamento como o consultor o grava quando salta os dois campos: a coluna
 * é `int NOT NULL`, por isso o que lá fica é `0` — e não `null`, que era o que
 * o `?? 0` da ficha julgava estar a apanhar.
 *
 * Preço e área PREENCHIDOS de propósito: o que aqui se mede são os quartos, e
 * com eles a zero também a asserção poderia disparar pela LF-100295.
 */
const unfilled = {
    id: 21,
    title: 'Apartamento em Faro',
    listing_type: 'buy',
    location: 'Faro',
    city: 'Faro',
    property_type: 'apartamento',
    price: '185000.00',
    area: '92.00',
    lot_size: '0.00',
    formatted_price: '185.000€',
    formatted_area: '92 m²',
    formatted_lot_size: null,
    bedrooms: 0,
    bathrooms: 0,
    description: 'Apartamento remodelado no centro.',
    images: [],
    is_highlighted: false,
};

/** O controlo positivo: o MESMO apartamento, com os dois campos preenchidos. */
const filled = { ...unfilled, id: 22, bedrooms: 3, bathrooms: 2 };

const settings = { is_simplified_mode: false, hero_text: 'Encontre a sua casa' };

const BED = '20.077';    // largura própria do BedIcon
const SHOWER = '19.767'; // largura própria do ShowerIcon
const HOUSE = '18.162';  // a área, para provar que a linha não desapareceu toda

/** Quantas vezes a página desenhou aquele ícone. */
const iconCount = (html, width) => (html.match(new RegExp(`width="${width.replace('.', '\\.')}"`, 'g')) || []).length;

/**
 * O conteúdo do primeiro `<span>` a seguir a CADA ocorrência do ícone — um por
 * estatística desenhada. Lista, e não um só: as páginas de índice desenham o
 * mesmo cartão em mais do que um bloco (destaque / sem destaque), e um
 * `indexOf` sozinho só via o primeiro.
 */
function statsBesideIcon(html, iconWidth) {
    const needle = `width="${iconWidth}"`;
    const out = [];
    let at = 0;
    while ((at = html.indexOf(needle, at)) !== -1) {
        const m = /<span[^>]*>([^<]*)<\/span>/.exec(html.slice(at));
        out.push(m ? m[1] : null);
        at += needle.length;
    }
    return out;
}

/**
 * A afirmação por preencher desapareceu — e desapareceu O ÍCONE, não só o
 * número. Um `<span>` vazio ao lado de um ícone de cama continua a ser uma
 * linha de factos com um facto em branco; e foi assim que um mutante da área
 * sobreviveu antes de a LF-100295 passar a contar ícones.
 */
function assertRoomsHidden(html, where) {
    assert.strictEqual(iconCount(html, BED), 0, `${where}: ainda desenhou o ícone de quartos`);
    assert.strictEqual(iconCount(html, SHOWER), 0, `${where}: ainda desenhou o ícone de casas de banho`);
    // E o «0» não reapareceu por outro caminho (texto solto, legenda, título).
    const text = plain(html);
    assert.ok(!/(?<![\d.,])0\s*quartos/i.test(text), `${where}: ainda escreve «0 quartos»`);
    assert.ok(!/(?<![\d.,])0\s*casas de banho/i.test(text), `${where}: ainda escreve «0 casas de banho»`);
}

/**
 * O CONTROLO POSITIVO propriamente dito: os números reais continuam lá, em
 * TODAS as estatísticas desenhadas — não basta uma sobreviver.
 */
function assertRoomsShown(html, where) {
    const beds = statsBesideIcon(html, BED);
    const showers = statsBesideIcon(html, SHOWER);
    assert.ok(beds.length > 0, `${where}: não desenhou estatística de quartos nenhuma — a asserção seria vazia`);
    assert.ok(showers.length > 0, `${where}: não desenhou estatística de casas de banho nenhuma`);
    for (const v of beds) assert.strictEqual(v, '3', `${where}: perdeu o número de quartos (saiu «${v}»)`);
    for (const v of showers) assert.strictEqual(v, '2', `${where}: perdeu o número de casas de banho (saiu «${v}»)`);
}

/**
 * A guarda é CIRÚRGICA: esconde os dois campos por preencher e deixa a linha
 * de pé. Sem isto, apagar a linha inteira passava em `assertRoomsHidden`.
 */
function assertRowSurvives(html, where) {
    assert.ok(iconCount(html, HOUSE) > 0, `${where}: levou a linha inteira à frente — a área também desapareceu`);
    assert.ok(plain(html).includes('92 m²'), `${where}: perdeu a área do imóvel`);
}

const RealEstate = await loadPage('RealEstate.jsx', { inertiaStub: INERTIA_STUB });
const PropertyDetails = await loadPage('PropertyDetails.jsx', { inertiaStub: INERTIA_STUB });
const Favorites = await loadPage('Favorites.jsx', { inertiaStub: INERTIA_STUB });
const AdminHouses = await loadPage('Admin/Houses/Index.jsx', { inertiaStub: INERTIA_STUB });

// ----------------------------------------------------------- a ficha pública

test('ficha: um apartamento sem quartos preenchidos não anuncia «0»', () => {
    const html = renderPage(PropertyDetails, { property: unfilled });
    assertRoomsHidden(html, 'ficha');
    assertRowSurvives(html, 'ficha');
});

test('ficha (controlo positivo): 3 quartos e 2 casas de banho continuam a aparecer', () => {
    const html = renderPage(PropertyDetails, { property: filled });
    assertRoomsShown(html, 'ficha');
});

// A ficha desenha a linha DUAS vezes (topo e «Detalhes da Moradia»); o segundo
// bloco só existe quando há descrição. Ambos têm de obedecer à mesma regra —
// corrigir um e esquecer o outro dava um teste verde e meia página errada.
test('ficha: as DUAS linhas de estatísticas obedecem à regra', () => {
    const cheio = renderPage(PropertyDetails, { property: filled });
    assert.strictEqual(iconCount(cheio, BED), 2, 'a ficha deixou de desenhar as duas linhas — a asserção seguinte ficaria trivial');
    assert.strictEqual(iconCount(renderPage(PropertyDetails, { property: unfilled }), BED), 0);
});

// --------------------------------------------------------- o índice público

test('índice: um apartamento sem quartos preenchidos não anuncia «0»', () => {
    const html = renderPage(RealEstate, { settings, statistics: [], houses: [unfilled] });
    assertRoomsHidden(html, 'índice');
    assertRowSurvives(html, 'índice');
});

test('índice (controlo positivo): 3 e 2 continuam a aparecer', () => {
    assertRoomsShown(renderPage(RealEstate, { settings, statistics: [], houses: [filled] }), 'índice');
});

// O cartão em destaque desenha a linha noutro sítio do JSX, com outro ramo do
// ternário. São quatro blocos ao todo neste ficheiro e é preciso tocá-los aos
// quatro; este caso é o que prova que o ramo do destaque também foi.
test('índice (destaque): o mesmo, no ramo do cartão destacado', () => {
    const destaque = { ...unfilled, is_highlighted: true, highlight_message: 'Novidade' };
    assertRoomsHidden(renderPage(RealEstate, { settings, statistics: [], houses: [destaque] }), 'índice/destaque');
});

test('índice (destaque, controlo positivo): com quartos, o destaque mostra-os', () => {
    const destaque = { ...filled, is_highlighted: true, highlight_message: 'Novidade' };
    assertRoomsShown(renderPage(RealEstate, { settings, statistics: [], houses: [destaque] }), 'índice/destaque');
});

// -------------------------------------------------------------- os favoritos

test('favoritos: mesma regra que o índice', () => {
    const html = renderPage(Favorites, { houses: [unfilled] });
    assertRoomsHidden(html, 'favoritos');
    assertRowSurvives(html, 'favoritos');
});

test('favoritos (controlo positivo): 3 e 2 continuam a aparecer', () => {
    assertRoomsShown(renderPage(Favorites, { houses: [filled] }), 'favoritos');
});

test('favoritos (destaque): o ramo do cartão destacado também', () => {
    const destaque = { ...unfilled, is_highlighted: true, highlight_message: 'Novidade' };
    assertRoomsHidden(renderPage(Favorites, { houses: [destaque] }), 'favoritos/destaque');
});

test('favoritos (destaque, controlo positivo)', () => {
    const destaque = { ...filled, is_highlighted: true, highlight_message: 'Novidade' };
    assertRoomsShown(renderPage(Favorites, { houses: [destaque] }), 'favoritos/destaque');
});

// ------------------------------- a lista do backoffice (Gestão de Imóveis)
//
// Aqui a decisão é a OUTRA, e de propósito: a audiência é interna e quem gere
// imóveis precisa de ver a lacuna para a fechar. Esconder seria dar-lhe uma
// linha que não distingue «tratado» de «por tratar». É a mesma escolha que a
// LF-100295 fez para o preço nesta mesma lista («Preço não definido», âmbar).

const adminAuth = { user: { id: 1, name: 'Gestor', roles: [{ name: 'RealEstateManager' }] } };
const adminHouse = (house) => ({ auth: adminAuth, houses: [house], agents: [] });
const adminRow = (house) => plain(renderPage(AdminHouses, adminHouse({
    ...house, is_active: true, status: 'approved', created_at: '2026-09-23 10:00:00',
})));

test('backoffice: sem quartos preenchidos diz «não definidos», não «0 quartos»', () => {
    const text = adminRow(unfilled);
    assert.ok(text.includes('Quartos não definidos'), 'a célula dos quartos não assinalou a lacuna');
    assert.ok(text.includes('Casas de banho não definidas'), 'a célula das casas de banho não assinalou a lacuna');
    assert.ok(!/(?<![\d.,])0\s*quartos/i.test(text), 'ainda escreve «0 quartos»');
    assert.ok(!/(?<![\d.,])0\s*casas de banho/i.test(text), 'ainda escreve «0 casas de banho»');
});

test('backoffice (controlo positivo): com quartos, mostra «3 quartos» e não a nota', () => {
    const text = adminRow(filled);
    assert.ok(text.includes('3 quartos'), 'perdeu o número de quartos');
    assert.ok(text.includes('2 casas de banho'), 'perdeu o número de casas de banho');
    assert.ok(!text.includes('Quartos não definidos'), 'marcou como por definir um imóvel preenchido');
    assert.ok(!text.includes('Casas de banho não definidas'), 'marcou como por definir um imóvel preenchido');
});

// ---------------------------------------------------------------- a lib, só

test('roomCountLabel: 0 e "0" são ausência; 3 e "3" são três', async () => {
    const { roomCountLabel } = await import('../../resources/js/lib/propertyDisplay.js');
    assert.strictEqual(roomCountLabel(0), null);
    assert.strictEqual(roomCountLabel('0'), null);
    assert.strictEqual(roomCountLabel(null), null);
    assert.strictEqual(roomCountLabel(undefined), null);
    assert.strictEqual(roomCountLabel(''), null);
    assert.strictEqual(roomCountLabel('abc'), null);
    assert.strictEqual(roomCountLabel(-1), null);
    assert.strictEqual(roomCountLabel(3), '3');
    assert.strictEqual(roomCountLabel('3'), '3');
});

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) process.exit(1);
