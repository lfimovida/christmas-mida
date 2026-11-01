// LF-100460 (parte 1) — publicações para redes sociais do imóvel.
//
// 1. A imagem: lib/socialPost.js desenha a pré-visualização E o PNG que se
//    descarrega (uma função só). Corre aqui contra um contexto 2D falso que
//    grava as chamadas e mede o texto: o texto cabe na largura, acaba dentro
//    da margem de baixo, a fotografia cobre sem deformar, sem fotografia o
//    fundo é o da marca.
// 2. O cartão renderizado: fechado pela porta mostra a razão e nenhum botão
//    de criar; aberto mostra os quatro formatos com os píxeis; cada
//    publicação mostra a legenda, «Descarregar imagem» e «Copiar legenda».
//
// Correr: `node tests/js/realEstateSocialPost.test.mjs`.
import assert from 'node:assert';
import { loadModule, loadPage, plain, renderPage } from './renderPage.mjs';

let passed = 0;
function test(name, fn) {
    fn();
    passed++;
    console.log('  ok -', name);
}

const lib = await loadModule('lib/socialPost.js');
const Card = await loadPage('../Components/RealEstateProcesses/SocialPostsCard.jsx');

/** Um contexto 2D falso: mede cada caráter como 0,55 do tamanho da letra. */
function fakeCtx() {
    const calls = [];
    let font = '10px x';
    const size = () => Number((/(\d+)px/.exec(font) || [0, 10])[1]);
    return {
        calls,
        set font(v) { font = v; }, get font() { return font; },
        fillStyle: null, textBaseline: null,
        clearRect: (...a) => calls.push(['clearRect', ...a]),
        fillRect: (...a) => calls.push(['fillRect', ...a]),
        drawImage: (...a) => calls.push(['drawImage', ...a]),
        fillText(text, x, y) { calls.push(['fillText', text, x, y, size(), font]); },
        measureText: (t) => ({ width: String(t).length * size() * 0.55 }),
        createLinearGradient: () => ({ addColorStop() {} }),
    };
}

const FORMATS = { square: [1080, 1080], portrait: [1080, 1350], story: [1080, 1920], landscape: [1200, 630] };
const fields = {
    kicker: 'Vende-se', headline: 'Moradia T4 com piscina e jardim, a dois passos do centro histórico e da estação',
    price_label: '240.000 €', location_label: 'Rua Direita, Vila Real', cta: 'Marque a sua visita com a L&F Imovida.',
};

// ------------------------------------------------------------ 1. a imagem

for (const [format, [width, height]] of Object.entries(FORMATS)) {
    test(`${format}: o texto cabe na largura e acaba dentro da margem de baixo`, () => {
        const ctx = fakeCtx();
        const drawn = lib.drawSocialPost(ctx, { format, width, height, fields }, null);
        const L = lib.layout(width, height);
        const texts = ctx.calls.filter((c) => c[0] === 'fillText');
        assert.ok(texts.length >= 5, 'marca, etiqueta, título, preço, localização, chamada');
        for (const [, text, x, y, size] of texts) {
            assert.ok(x >= L.pad, `${text} começa dentro da margem`);
            assert.ok(text.length * size * 0.55 <= L.textWidth + 0.5, `«${text}» passa da largura`);
            assert.ok(y + size <= height - L.pad + 1, `«${text}» passa da margem de baixo (${y + size} > ${height - L.pad})`);
            assert.ok(y >= 0, `«${text}» acima da imagem`);
        }
        assert.ok(drawn.headline.length <= 3, 'título em 3 linhas no máximo');
        assert.deepEqual(drawn.price, ['240.000 €']);
        assert.deepEqual(drawn.kicker, ['Vende-se']);
    });
}

test('sem fotografia o fundo é o da marca; com fotografia ela cobre sem deformar', () => {
    const none = fakeCtx();
    assert.equal(lib.drawSocialPost(none, { width: 1080, height: 1080, fields }, null).photo, false);
    assert.ok(none.calls.some((c) => c[0] === 'fillRect' && c[1] === 0 && c[3] === 1080 && c[4] === 1080));
    assert.ok(!none.calls.some((c) => c[0] === 'drawImage'));

    const ctx = fakeCtx();
    const img = { naturalWidth: 4000, naturalHeight: 3000 };
    assert.equal(lib.drawSocialPost(ctx, { width: 1080, height: 1920, fields }, img).photo, true);
    const [, , sx, sy, sw, sh, dx, dy, dw, dh] = ctx.calls.find((c) => c[0] === 'drawImage');
    assert.deepEqual([dx, dy, dw, dh], [0, 0, 1080, 1920]);
    assert.ok(Math.abs(sw / sh - 1080 / 1920) < 1e-9, 'a proporção da fonte é a do destino: não deforma');
    assert.ok(sx >= 0 && sy >= 0 && sx + sw <= 4000 + 1e-9 && sh <= 3000 + 1e-9, 'recorta dentro da fotografia');
});

test('campos vazios não desenham nada (nem a faixa da etiqueta)', () => {
    const ctx = fakeCtx();
    const drawn = lib.drawSocialPost(ctx, { width: 1080, height: 1080, fields: { headline: 'Só o título' } }, null);
    assert.deepEqual(drawn.headline, ['Só o título']);
    assert.equal(drawn.kicker, undefined);
    assert.equal(drawn.price, undefined);
    const texts = ctx.calls.filter((c) => c[0] === 'fillText').map((c) => c[1]);
    assert.deepEqual(texts, ['L&F Imovida', 'Só o título']);
});

test('wrapLines: corta por palavras, nunca a meio, e marca o que sobrou com «…»', () => {
    const measure = (t) => t.length;
    assert.deepEqual(lib.wrapLines('um dois tres quatro', 9, measure, 3), ['um dois', 'tres', 'quatro']);
    assert.deepEqual(lib.wrapLines('um dois tres quatro cinco', 9, measure, 2), ['um dois', 'tres…']);
    assert.deepEqual(lib.wrapLines('', 9, measure, 2), []);
    assert.deepEqual(lib.wrapLines('  muitos    espaços  ', 30, measure, 1), ['muitos espaços']);
});

test('nome do ficheiro e caracteres da legenda (um emoji conta um, como no servidor)', () => {
    assert.equal(lib.fileName('LFI.10/2026', { format: 'story', width: 1080, height: 1920 }), 'publicacao-LFI.10-2026-story-1080x1920.png');
    assert.equal(lib.captionLeft('Casa 🏡', 10), 4);
    assert.equal(lib.captionLeft('', 2200), 2200);
});

// ------------------------------------------------------------ 2. o cartão

const constants = {
    advertisingStage: 'Anúncio do Imóvel',
    stages: ['Novo', 'Marketing do Imóvel', 'Anúncio do Imóvel'],
    socialPostFormats: FORMATS,
    socialPostFormatLabels: { square: 'Quadrado (Instagram e Facebook)', portrait: 'Vertical 4:5 (Instagram)', story: 'Story / Reels 9:16', landscape: 'Horizontal (Facebook e LinkedIn)' },
    socialPostTextFields: { kicker: 'Etiqueta', headline: 'Título', price_label: 'Preço', location_label: 'Localização', cta: 'Chamada à ação' },
    socialPostFieldMax: { kicker: 30, headline: 80, price_label: 30, location_label: 80, cta: 60 },
    socialPostCaptionMax: 2200,
};
const post = {
    id: 3, format: 'square', format_label: 'Quadrado (Instagram e Facebook)', width: 1080, height: 1080, fields,
    caption: 'Vende-se — Moradia T4\n\n#LFImovida #VilaReal', hero_house_image_id: null, hero_src: null, hero_status: 'no_photos',
    changes: [{ field: 'price', label: 'Preço', before: '240.000 €', after: '219.000 €' }], property_missing: false,
    created_by: 'Ana Consultora', updated_by: null, updated_at_formatted: '01-11-2026 10:00',
};
const proc = (extra = {}) => ({ id: 7, number: 'LFI.7', stage: 'Anúncio do Imóvel', social_posts: [], social_posts_locked_reason: null, marketing: { images: [] }, ...extra });
const html = (p, canManage = true) => renderPage(Card, { process: p, constants, canManage });

test('aberto: os quatro formatos com os píxeis da rede', () => {
    const out = html(proc());
    assert.match(out, /data-testid="social-post-formats"/);
    for (const label of Object.values(constants.socialPostFormatLabels)) assert.ok(plain(out).includes(label), label);
    assert.ok(plain(out).includes('1080 × 1920 px'));
    assert.ok(plain(out).includes('1200 × 630 px'));
    assert.ok(plain(out).includes('Ainda não há publicações neste processo.'));
});

test('fechado pela porta: diz porquê e não oferece criar', () => {
    const out = html(proc({ social_posts_locked_reason: 'As publicações deste imóvel só abrem depois de a L&F ter autorização para anunciar o imóvel: falta o contrato.' }));
    assert.ok(plain(out).includes('As publicações deste imóvel só abrem'));
    assert.doesNotMatch(out, /social-post-formats/);
});

test('sem permissão: vê as publicações, sem criar, editar nem remover', () => {
    const out = html(proc({ social_posts: [post] }), false);
    assert.match(out, /data-testid="social-post"/);
    assert.doesNotMatch(out, /social-post-formats/);
    assert.ok(!plain(out).includes('Editar'));
    assert.doesNotMatch(out, /Remover a publicação/);
    assert.ok(plain(out).includes('Descarregar imagem'), 'descarregar e copiar são leitura');
});

test('uma publicação: a imagem no tamanho da rede, a legenda, descarregar, copiar e o que mudou', () => {
    const out = html(proc({ social_posts: [post] }));
    assert.match(out, /<canvas[^>]*width="1080"[^>]*height="1080"/);
    assert.ok(plain(out).includes('#LFImovida #VilaReal'));
    assert.ok(plain(out).includes('Descarregar imagem'));
    assert.ok(plain(out).includes('Copiar legenda'));
    assert.match(out, /data-testid="social-post-changes"/);
    assert.ok(plain(out).includes('240.000 € → 219.000 €'));
    assert.ok(plain(out).includes('O imóvel ainda não tem fotografias'));
    assert.ok(plain(out).includes('Editar'));
});

console.log(`\n${passed} testes passaram`);
