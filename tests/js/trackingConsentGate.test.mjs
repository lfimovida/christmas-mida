// LF-1135 — as tags de marketing (Google Ads gtag + Meta Pixel) só carregam
// depois de a pessoa aceitar a categoria «marketing» no banner de cookies.
//
//   node --test tests/js/trackingConsentGate.test.mjs
//
// Porquê um teste de comportamento: com as enhanced conversions ligadas, o
// gtag lê os campos dos formulários (o email incluído) e envia-os para o
// google.com/ccm À MEDIDA QUE A PESSOA ESCREVE. Não basta não disparar a
// conversão — o script não pode sequer entrar na página antes do
// consentimento. O CookieConsentGatingTest (PHP) só lê o código-fonte; aqui
// corre-se o tracking.js a sério contra um document/window falsos e conta-se
// o que ele injeta.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { build } from 'esbuild';
import { bundleDir } from './bundleDir.mjs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const bundle = join(bundleDir('tracking-'), 'tracking.mjs');

// Um só bundle com os dois módulos: o teste precisa do initTracking e do
// saveConsent que o banner usa, a partilhar o mesmo document falso.
await build({
    stdin: {
        contents: "export * from './tracking.js'; export * from './cookieConsent.js';",
        resolveDir: join(root, 'resources/js/lib'),
    },
    outfile: bundle,
    bundle: true,
    format: 'esm',
    platform: 'neutral',
    logLevel: 'silent',
});

const GOOGLE_ADS_ID = 'AW-TESTE';
let loads = 0;

/** Um browser mínimo: cookies, <head>, eventos e o que as tags tocam. */
function fakeBrowser({ cookies = {}, tracking = {}, pathname = '/', referrer = '' } = {}) {
    const jar = new Map(Object.entries(cookies));
    const injected = [];
    const events = new EventTarget();
    let reloads = 0;

    const document = {
        get cookie() {
            return [...jar].map(([k, v]) => `${k}=${v}`).join('; ');
        },
        set cookie(value) {
            const [pair, ...attributes] = value.split('; ');
            const name = pair.slice(0, pair.indexOf('='));
            if (attributes.some((a) => a === 'Max-Age=0')) {
                jar.delete(name);
            } else {
                jar.set(name, pair.slice(pair.indexOf('=') + 1));
            }
        },
        referrer,
        head: { appendChild: (el) => injected.push(el) },
        createElement: (tag) => ({ tagName: tag }),
        getElementsByTagName: () => [{ parentNode: { insertBefore: (el) => injected.push(el) } }],
    };

    const window = {
        __lfTracking: { googleAdsId: GOOGLE_ADS_ID, googleAdsConversionLabel: 'rotulo', metaPixelId: '123', ...tracking },
        location: {
            hostname: 'lf-staging-consent.outsmartis.dev',
            protocol: 'https:',
            pathname,
            href: `https://lf-staging-consent.outsmartis.dev${pathname}`,
            reload: () => { reloads += 1; },
        },
        addEventListener: events.addEventListener.bind(events),
        removeEventListener: events.removeEventListener.bind(events),
        dispatchEvent: events.dispatchEvent.bind(events),
    };

    globalThis.window = window;
    globalThis.document = document;

    const sources = () => injected.map((el) => el.src).filter(Boolean);

    return { window, document, sources, reloads: () => reloads };
}

/** Cada teste com o módulo acabado de carregar (o tracking.js guarda estado). */
async function freshTracking() {
    return import(`${pathToFileURL(bundle).href}?n=${++loads}`);
}

function storedConsent(preferences) {
    return encodeURIComponent(JSON.stringify({ version: 1, decidedAt: '2026-09-11T10:00:00Z', ...preferences }));
}

test('sem decisão nenhuma, nada é injetado e o gtag não existe', async () => {
    const browser = fakeBrowser();
    const { initTracking } = await freshTracking();

    initTracking();

    assert.deepEqual(browser.sources(), []);
    assert.equal(browser.window.gtag, undefined);
    assert.equal(browser.window.dataLayer, undefined);
    assert.equal(browser.window.fbq, undefined);
});

test('recusar os não essenciais não carrega nada', async () => {
    const browser = fakeBrowser();
    const { initTracking, saveConsent, DENY_ALL } = await freshTracking();

    initTracking();
    saveConsent(DENY_ALL);

    assert.deepEqual(browser.sources(), []);
    assert.equal(browser.window.gtag, undefined);
});

test('aceitar só análise e funcionalidade não carrega as tags de marketing', async () => {
    const browser = fakeBrowser({
        cookies: { lf_cookie_consent: storedConsent({ analytics: true, functionality: true, marketing: false }) },
    });
    const { initTracking } = await freshTracking();

    initTracking();

    assert.deepEqual(browser.sources(), []);
    assert.equal(browser.window.gtag, undefined);
});

test('o consentimento de marketing já guardado carrega o gtag e o pixel ao arrancar', async () => {
    const browser = fakeBrowser({
        cookies: { lf_cookie_consent: storedConsent({ analytics: false, functionality: false, marketing: true }) },
    });
    const { initTracking } = await freshTracking();

    initTracking();

    assert.ok(browser.sources().some((src) => src === `https://www.googletagmanager.com/gtag/js?id=${GOOGLE_ADS_ID}`));
    assert.ok(browser.sources().some((src) => src.includes('connect.facebook.net')));
    assert.equal(typeof browser.window.gtag, 'function');
});

test('aceitar no banner carrega as tags nesse momento, sem recarregar a página', async () => {
    const browser = fakeBrowser();
    const { initTracking, saveConsent, ACCEPT_ALL } = await freshTracking();

    initTracking();
    assert.deepEqual(browser.sources(), []);

    saveConsent(ACCEPT_ALL);

    assert.equal(browser.sources().filter((src) => src.includes('googletagmanager.com')).length, 1);
});

// Sessão autenticada (backoffice): a staff escreve emails de CLIENTES nos
// formulários, e o consentimento de cookies da staff não cobre dados de outros.

const MARKETING_ONLY = storedConsent({ analytics: false, functionality: false, marketing: true });

test('numa sessão autenticada nada carrega, mesmo com marketing aceite', async () => {
    const browser = fakeBrowser({ cookies: { lf_cookie_consent: MARKETING_ONLY } });
    const { initTracking } = await freshTracking();

    initTracking({ authenticated: true });

    assert.deepEqual(browser.sources(), []);
    assert.equal(browser.window.gtag, undefined);
    assert.equal(browser.window.fbq, undefined);
});

test('aceitar o banner já dentro do backoffice não carrega nada', async () => {
    const browser = fakeBrowser();
    const { initTracking, saveConsent, ACCEPT_ALL } = await freshTracking();

    initTracking({ authenticated: true });
    saveConsent(ACCEPT_ALL);

    assert.deepEqual(browser.sources(), []);
});

test('entrar na conta com as tags carregadas recarrega a página para as tirar', async () => {
    const browser = fakeBrowser({ cookies: { lf_cookie_consent: MARKETING_ONLY } });
    const { initTracking, setTrackingAuthenticated } = await freshTracking();

    initTracking();
    assert.ok(browser.sources().length > 0);

    setTrackingAuthenticated(true);

    assert.equal(browser.reloads(), 1);
});

test('entrar na conta sem tags carregadas não recarrega e deixa de as poder carregar', async () => {
    const browser = fakeBrowser();
    const { initTracking, setTrackingAuthenticated, saveConsent, ACCEPT_ALL } = await freshTracking();

    initTracking();
    setTrackingAuthenticated(true);
    saveConsent(ACCEPT_ALL);

    assert.equal(browser.reloads(), 0);
    assert.deepEqual(browser.sources(), []);
});

// Ambiente sem chaves de tracking (LF-1135): o consentimento não pode inventar
// tags. Com os IDs vazios não há nada para injetar — é o que torna uma staging
// segura por construção, e não por alguém se lembrar de definir três variáveis.

test('sem IDs configurados, aceitar tudo não injeta tag nenhuma', async () => {
    const browser = fakeBrowser({
        cookies: { lf_cookie_consent: MARKETING_ONLY },
        tracking: { googleAdsId: '', googleAdsConversionLabel: '', metaPixelId: '' },
    });
    const { initTracking } = await freshTracking();

    initTracking();

    assert.deepEqual(browser.sources(), []);
    assert.equal(browser.window.gtag, undefined);
    assert.equal(browser.window.fbq, undefined);
});

test('sem IDs configurados não há alvo de conversão', async () => {
    fakeBrowser({ tracking: { googleAdsId: '', googleAdsConversionLabel: '', metaPixelId: '' } });
    const { googleAdsSendTo } = await freshTracking();

    assert.equal(googleAdsSendTo(), null);
});

// Sair da conta: o mesmo consentimento tem de dar o mesmo resultado, quer as
// tags estivessem carregadas no momento do login, quer não.

test('sair da conta numa página servida autenticada recarrega para as tags voltarem', async () => {
    const browser = fakeBrowser({ cookies: { lf_cookie_consent: MARKETING_ONLY } });
    const { initTracking, setTrackingAuthenticated } = await freshTracking();

    initTracking({ authenticated: true });
    assert.deepEqual(browser.sources(), []);

    setTrackingAuthenticated(false);

    assert.equal(browser.reloads(), 1);
});

test('sair da conta sem consentimento de marketing não recarrega nada', async () => {
    const browser = fakeBrowser();
    const { initTracking, setTrackingAuthenticated } = await freshTracking();

    initTracking({ authenticated: true });
    setTrackingAuthenticated(false);

    assert.equal(browser.reloads(), 0);
    assert.deepEqual(browser.sources(), []);
});

test('quem entrou e saiu sem recarregar volta a ter tags sem recarregar', async () => {
    const browser = fakeBrowser();
    const { initTracking, setTrackingAuthenticated, saveConsent, ACCEPT_ALL } = await freshTracking();

    initTracking();
    setTrackingAuthenticated(true);
    saveConsent(ACCEPT_ALL);
    assert.deepEqual(browser.sources(), []);

    setTrackingAuthenticated(false);

    assert.equal(browser.reloads(), 0);
    assert.ok(browser.sources().some((src) => src.includes('googletagmanager.com')));
});

// LF-100874 — as páginas de token do cliente (/publico/docs/<token>, …) nunca
// carregam as tags: o gtag e o pixel mandam o URL, e o token é a credencial.
// O servidor já não publica os IDs nelas; isto é a segunda rede, no browser.

const TOKEN = 'Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4zAb3dEf6hIj9kLm2nOp5qRs8tUv1wXy4z';

test('numa página de token nada carrega, mesmo com marketing aceite e IDs na página', async () => {
    for (const pathname of [`/publico/docs/${TOKEN}`, `/publico/escolha/${TOKEN}`, '/publico/simulacoes', `/marketing/confirmar/${TOKEN}`]) {
        const browser = fakeBrowser({ cookies: { lf_cookie_consent: MARKETING_ONLY }, pathname });
        const { initTracking } = await freshTracking();

        initTracking();

        assert.deepEqual(browser.sources(), [], pathname);
        assert.equal(browser.window.gtag, undefined, pathname);
        assert.equal(browser.window.fbq, undefined, pathname);
    }
});

test('nos simuladores as tags carregam e o gtag recebe o URL sem tokens', async () => {
    const browser = fakeBrowser({
        cookies: { lf_cookie_consent: MARKETING_ONLY },
        pathname: '/publico/simular/vida-pleno',
        referrer: `https://lf-staging-consent.outsmartis.dev/publico/docs/${TOKEN}?x=${TOKEN}#a`,
    });
    const { initTracking } = await freshTracking();

    initTracking();

    assert.ok(browser.sources().some((src) => src.includes('googletagmanager.com')));
    const calls = browser.window.dataLayer.map((args) => [...args]);
    const expected = {
        page_location: 'https://lf-staging-consent.outsmartis.dev/publico/simular/vida-pleno',
        page_referrer: 'https://lf-staging-consent.outsmartis.dev/publico/docs/:token',
    };
    assert.deepEqual(calls.find((args) => args[0] === 'set')[1], expected);
    assert.deepEqual(calls.find((args) => args[0] === 'config')[2], expected);
    // The pixel must not send its own PageView (with the new URL) on Inertia visits.
    assert.equal(browser.window.fbq.disablePushState, true);
});

test('uma visita Inertia de um simulador para uma página de token recarrega para tirar as tags', async () => {
    const browser = fakeBrowser({ cookies: { lf_cookie_consent: MARKETING_ONLY }, pathname: '/publico/simular/saude' });
    const { initTracking, setTrackingAuthenticated } = await freshTracking();

    initTracking();
    assert.ok(browser.sources().length > 0);

    browser.window.location.pathname = `/publico/docs/${TOKEN}`;
    setTrackingAuthenticated(false);

    assert.equal(browser.reloads(), 1);
});

test('scrubUrl e isTagFreePath', async () => {
    fakeBrowser();
    const { scrubUrl, isTagFreePath } = await freshTracking();

    assert.equal(scrubUrl(`https://lfimovida.pt/publico/rgpd/${TOKEN}/aceitar?t=1#x`), 'https://lfimovida.pt/publico/rgpd/:token/aceitar');
    assert.equal(scrubUrl('https://lfimovida.pt/x/123e4567-e89b-12d3-a456-426614174000'), 'https://lfimovida.pt/x/:token');
    assert.equal(scrubUrl('https://lfimovida.pt/imoveis/apartamento-t2-lisboa'), 'https://lfimovida.pt/imoveis/apartamento-t2-lisboa');
    assert.equal(scrubUrl(''), '');
    assert.equal(scrubUrl('not a url'), '');

    assert.equal(isTagFreePath('/publico/simular/vida-pleno'), false);
    assert.equal(isTagFreePath('/'), false);
    assert.equal(isTagFreePath('/cookies'), false);
    assert.equal(isTagFreePath('/publico'), true);
    assert.equal(isTagFreePath(`/reset-password/${TOKEN}`), true);
});
