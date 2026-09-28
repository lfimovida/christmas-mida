// LF-100298 — os elementos FIXOS ao fundo (o botão da Mida, os toasts, o
// painel da Mida aberto) têm de subir acima do aviso de cookies enquanto ele
// está à vista, e voltar ao sítio quando é dispensado.
//
// Porque é que a LF-100296 não chegava: aquela correcção reserva espaço NO
// FLUXO (padding do body). Um elemento `position: fixed` é posicionado contra
// a janela, não contra o documento, e não vê reserva nenhuma. Só um motor de
// layout real diz quem responde ao `elementFromPoint` no centro do botão da
// Mida, por isso isto é um teste de browser, com o mesmo arnês do
// avisoCookiesReservaEspaco.test.mjs (Chromium próprio do Playwright, nunca o
// Chrome partilhado).
//
// Mede-se às três alturas de janela do cartão (700, 1000, 1200) em ecrã largo
// e a 390 de largura, onde o aviso é quase o dobro da altura.
//
// Correr: `node tests/js/avisoCookiesFixosAoFundo.test.mjs`
import assert from 'node:assert';
import { build } from 'esbuild';
import { execFileSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const VIEWPORTS = [700, 1000, 1200];
const LARGURAS = [1280, 390];

// A distância base do botão da Mida ao fundo (MidaWidget.jsx: 1.25rem, sem
// safe-area num browser de secretária). É o que tem de voltar a valer quando
// o aviso sai.
const MIDA_BASE_PX = 20;

let chromium;

try {
    ({ chromium } = await import('playwright'));
} catch {
    console.error('ERRO: o pacote playwright não está instalado — `npm ci`. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'cookie-fixed-'));

// 1. O CSS do projeto, compilado pelo Tailwind com a configuração REAL — é
//    aqui que entra a regra da correcção (resources/css/app.css).
const cssOut = join(dir, 'app.css');
execFileSync(
    join(root, 'node_modules', '.bin', 'tailwindcss'),
    ['-c', join(root, 'tailwind.config.js'), '-i', join(root, 'resources/css/app.css'), '-o', cssOut, '--minify'],
    { cwd: root, stdio: 'pipe' },
);

// 2. Fixture + componentes reais, num bundle para o browser.
const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import Page from '${join(root, 'tests/js/fixtures/cookieNoticeFixedPage.jsx')}';
     window.route = (name) => '/__route__/' + name;
     createRoot(document.getElementById('app')).render(
         <Page comToast={new URLSearchParams(location.search).has('toast')} />
     );`,
);

const bundle = join(dir, 'bundle.js');
await build({
    entryPoints: [entry],
    outfile: bundle,
    bundle: true,
    format: 'iife',
    platform: 'browser',
    jsx: 'automatic',
    logLevel: 'silent',
    define: { 'import.meta.env': '{}', 'process.env.NODE_ENV': '"production"' },
    alias: { '@': join(root, 'resources/js') },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl' },
});

const html = `<!doctype html><html><head><meta charset="utf-8">
<style>${readFileSync(cssOut, 'utf8')}</style>
<style>body { margin: 0 }</style>
</head><body><div id="app"></div><script>${readFileSync(bundle, 'utf8')}</script></body></html>`;

async function abrirBrowser() {
    for (const opcoes of [{}, { channel: 'chrome' }, { executablePath: '/usr/bin/google-chrome' }]) {
        try {
            return await chromium.launch(opcoes);
        } catch {
            // tenta o seguinte
        }
    }

    return null;
}

// Servido por HTTP: em `about:blank` não há `document.cookie`, e é o cookie
// de consentimento que decide se o aviso aparece. Qualquer outro pedido (a
// Mida pergunta ao servidor por mensagens proactivas, a imagem do botão)
// recebe um 404 vazio — a Mida trata isso como «nada a dizer».
const servidor = createServer((req, res) => {
    if (req.url === '/' || req.url.startsWith('/?')) {
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        res.end(html);
        return;
    }
    res.writeHead(404, { 'Content-Type': 'application/json' });
    res.end('{}');
});

await new Promise((ok) => servidor.listen(0, '127.0.0.1', ok));
const urlBase = `http://127.0.0.1:${servidor.address().port}/`;

const browser = await abrirBrowser();

if (!browser) {
    console.error('ERRO: não há Chromium nem Chrome para correr o teste de layout. ESTE TESTE NÃO CORREU.');
    servidor.close();
    process.exit(1);
}

const AVISO = '[role="dialog"][aria-labelledby="cookie-consent-title"]';
const MIDA = 'button[aria-label="Abrir assistente Mida"]';
const TOAST = '[data-sonner-toast]';

async function abrir(altura, largura, { comToast = false } = {}) {
    const page = await browser.newPage({ viewport: { width: largura, height: altura } });
    await page.goto(comToast ? `${urlBase}?toast=1` : urlBase, { waitUntil: 'load' });
    await page.waitForSelector(AVISO);
    await page.waitForSelector(MIDA);
    if (comToast) await page.waitForSelector(TOAST);
    // Assentar: o ResizeObserver publica a altura e o toast termina a entrada.
    await page.waitForTimeout(600);

    return page;
}

/** Quem responde ao clique no centro do botão da Mida, e onde calham as coisas. */
function medir(page) {
    return page.evaluate(({ AVISO, MIDA, TOAST }) => {
        const aviso = document.querySelector(AVISO);
        const botao = document.querySelector(MIDA);
        const toast = document.querySelector(TOAST);
        const b = botao.getBoundingClientRect();
        const noCentro = document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2);
        const a = aviso ? aviso.getBoundingClientRect() : null;

        return {
            avisoTopo: a ? a.top : null,
            avisoAltura: a ? Math.round(a.height) : null,
            botaoTopo: Math.round(b.top),
            botaoAltura: b.height,
            botaoFundo: b.bottom,
            distanciaAoFundo: Math.round(window.innerHeight - b.bottom),
            quemResponde: noCentro === botao || botao.contains(noCentro)
                ? 'mida'
                : (noCentro?.closest(AVISO) ? 'aviso' : noCentro?.tagName.toLowerCase()),
            toastFundo: toast ? toast.getBoundingClientRect().bottom : null,
            bottomDoContentor: getComputedStyle(botao.parentElement).bottom,
            marca: document.documentElement.classList.contains('lf-cookie-notice-open'),
        };
    }, { AVISO, MIDA, TOAST });
}

let passed = 0;
async function test(name, fn) {
    await fn();
    passed++;
    console.log('  ok -', name);
}

for (const largura of LARGURAS) {
    for (const altura of VIEWPORTS) {
        await test(`${largura}×${altura}: a Mida e o toast ficam acima do aviso`, async () => {
            const page = await abrir(altura, largura);
            const m = await medir(page);
            const paginaToast = await abrir(altura, largura, { comToast: true });
            m.toastFundo = (await medir(paginaToast)).toastFundo;
            await paginaToast.close();

            console.log(
                `     aviso ${Math.round(m.avisoTopo)} (altura ${m.avisoAltura}) / ` +
                    `mida ${m.botaoTopo}–${Math.round(m.botaoFundo)} / toast fundo ${Math.round(m.toastFundo)} / ` +
                    `centro da Mida → ${m.quemResponde}`,
            );

            // Âncora positiva: o aviso está mesmo à vista e marcou o <html>,
            // senão tudo o resto passaria por não haver nada a tapar.
            assert.ok(m.marca && m.avisoAltura > 100, 'o aviso está à vista e o <html> marcado');

            assert.strictEqual(
                m.quemResponde,
                'mida',
                `o centro do botão da Mida devolve "${m.quemResponde}" — está por baixo do aviso`,
            );
            assert.ok(
                m.botaoFundo <= m.avisoTopo,
                `o botão da Mida (fundo ${m.botaoFundo}) entra no aviso (topo ${m.avisoTopo})`,
            );
            // E sobe exactamente o que o aviso mede: a distância base mantém-se
            // por cima dele (1 px de tolerância: a altura publicada arredonda
            // para cima).
            assert.ok(
                Math.abs(m.avisoTopo - m.botaoFundo - MIDA_BASE_PX) <= 1.5,
                `a Mida devia ficar a ${MIDA_BASE_PX} px do topo do aviso, ficou a ${m.avisoTopo - m.botaoFundo}`,
            );
            assert.ok(
                m.toastFundo <= m.avisoTopo,
                `o toast (fundo ${m.toastFundo}) entra no aviso (topo ${m.avisoTopo})`,
            );
            // E guarda por cima do aviso a MESMA margem que o sonner guarda do
            // fundo da janela: 24 px, ou 16 px até 600 px de largura. Sem isto,
            // perder o bloco estreito da regra (o sonner troca de variável aos
            // 600 px) passava despercebido.
            // LF-100327: com o botão da Mida à vista a pilha sobe ainda a
            // altura do botão + 12 px (0,75 rem), para não o tapar — em
            // qualquer largura, porque o Toaster está no canto dela.
            const margemSonner = largura <= 600 ? 16 : 24;
            const folgaMida = m.botaoAltura + 12;
            assert.ok(
                Math.abs(m.avisoTopo - m.toastFundo - margemSonner - folgaMida) <= 1.5,
                `o toast devia ficar a ${margemSonner} + ${folgaMida} px do aviso, ficou a ${m.avisoTopo - m.toastFundo}`,
            );

            await page.close();
        });
    }
}

await test('ao dispensar o aviso, a Mida e o toast voltam ao sítio (sem folga permanente)', async () => {
    // Aqui com toast: só se mede geometria, não quem responde ao clique.
    const page = await abrir(1000, 1280, { comToast: true });
    const antes = await medir(page);

    await page.getByRole('button', { name: 'Rejeitar não essenciais' }).click();
    await page.waitForSelector(AVISO, { state: 'detached' });
    await page.waitForTimeout(400);

    const depois = await medir(page);
    console.log(
        `     com aviso: mida a ${antes.distanciaAoFundo} px do fundo; sem aviso: ${depois.distanciaAoFundo} px ` +
            `(bottom ${depois.bottomDoContentor})`,
    );

    // Âncora: com o aviso a Mida estava de facto levantada.
    assert.ok(antes.distanciaAoFundo > MIDA_BASE_PX + 100, 'com o aviso à vista a Mida estava levantada');
    assert.strictEqual(depois.marca, false, 'a marca sai do <html>');
    assert.strictEqual(depois.bottomDoContentor, `${MIDA_BASE_PX}px`, 'o bottom volta à base da Mida');
    assert.strictEqual(depois.distanciaAoFundo, MIDA_BASE_PX, 'a Mida volta a 20 px do fundo');
    assert.ok(
        depois.toastFundo > antes.toastFundo + 100,
        `o toast desce de volta (${antes.toastFundo} → ${depois.toastFundo})`,
    );

    await page.close();
});

await test('com «Personalizar» o aviso cresce e a Mida sobe com ele', async () => {
    const page = await abrir(1000, 1280);
    const antes = await medir(page);

    await page.getByRole('button', { name: 'Personalizar' }).click();
    await page.waitForTimeout(300);
    const depois = await medir(page);

    assert.ok(depois.avisoAltura > antes.avisoAltura, 'o aviso cresce mesmo ao abrir as categorias');
    assert.strictEqual(depois.quemResponde, 'mida', `centro da Mida devolve "${depois.quemResponde}"`);
    assert.ok(depois.botaoFundo <= depois.avisoTopo, 'a Mida acompanha a altura nova');

    await page.close();
});

// A 390 de largura o aviso mede ~377 px (435 com «Personalizar»): num ecrã
// de 600-700 px sobra menos do que o cabeçalho da Mida (avatar, ~219 px) mais
// o compositor. Encolher a Sheet não chega se o cabeçalho não encolher com
// ela — o compositor era empurrado para fora da Sheet, para baixo do aviso
// (revisão do #377). O `elementFromPoint` não serve aqui: com a Sheet modal o
// Radix põe `pointer-events: none` no aviso e o ponto «atravessa-o», mesmo com
// o aviso pintado por cima. Mede-se geometria.
for (const [altura, personalizar] of [[844, false], [700, false], [700, true], [600, false]]) {
    const nome = `390×${altura}${personalizar ? ' com «Personalizar»' : ''}`;
    await test(`${nome}, com a Mida aberta, o compositor fica acima do aviso`, async () => {
        const page = await abrir(altura, 390);
        if (personalizar) {
            await page.getByRole('button', { name: 'Personalizar' }).click();
            await page.waitForTimeout(300);
        }
        await page.locator(MIDA).click();
        const caixa = page.getByPlaceholder('Escreva a sua mensagem…');
        await caixa.waitFor();
        await page.waitForTimeout(700); // animação de entrada da Sheet

        const m = await page.evaluate((AVISO) => {
            const aviso = document.querySelector(AVISO).getBoundingClientRect();
            const ta = document.querySelector('textarea[placeholder="Escreva a sua mensagem…"]');
            const t = ta.getBoundingClientRect();
            const s = ta.closest('[role="dialog"]').getBoundingClientRect();
            return { avisoTopo: aviso.top, avisoAltura: aviso.height, caixaTopo: t.top, caixaFundo: t.bottom, sheetFundo: s.bottom };
        }, AVISO);

        console.log(
            `     aviso ${Math.round(m.avisoTopo)} (altura ${Math.round(m.avisoAltura)}) / ` +
                `sheet até ${Math.round(m.sheetFundo)} / compositor ${Math.round(m.caixaTopo)}–${Math.round(m.caixaFundo)}`,
        );

        assert.ok(m.avisoAltura > 100, 'o aviso está à vista');
        assert.ok(m.caixaTopo > 0, 'o compositor está dentro da janela');
        assert.ok(m.caixaFundo <= m.sheetFundo, `o compositor (fundo ${m.caixaFundo}) sai da Sheet (fundo ${m.sheetFundo})`);
        assert.ok(m.caixaFundo <= m.avisoTopo, `o compositor (fundo ${m.caixaFundo}) está por baixo do aviso (topo ${m.avisoTopo})`);

        await page.close();
    });
}

await browser.close();
servidor.close();

console.log(`\n${passed} testes passaram.`);
