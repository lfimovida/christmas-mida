// LF-100327 — o canto inferior direito, depois do #377 (LF-100298):
//
//   1. um toast (sonner) não pode tapar o botão da Mida — os dois vivem no
//      canto inferior direito, e até 600 px o sonner estica os toasts à
//      largura toda, por isso a colisão existia com ou sem aviso de cookies;
//   2. com o aviso aberto, a Sheet da Mida não pode encolher até a área de
//      mensagens desaparecer (a 390×600 ficava com ~32 px, só o padding): a
//      área guarda ≥ 40 % da Sheet e, quando nem isso cabe acima do aviso, a
//      Sheet fica com um piso e passa a cobrir o aviso.
//
// Mede-se ao vidro, num Chromium do Playwright (nunca o Chrome partilhado),
// com os componentes reais: a mesma fixture do avisoCookiesFixosAoFundo.
//
// Correr: `node tests/js/cantoInferiorDireito.test.mjs`
import assert from 'node:assert';
import { build } from 'esbuild';
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { bundleDir } from './bundleDir.mjs';
import { createServer } from 'node:http';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

let chromium;

try {
    ({ chromium } = await import('playwright'));
} catch {
    console.error('ERRO: o pacote playwright não está instalado — `npm ci`. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}

const dir = bundleDir('canto-inferior-');

// O CSS do projeto, compilado com a configuração REAL do Tailwind: é lá que
// vivem as regras que aqui se medem (resources/css/app.css).
const cssOut = join(dir, 'app.css');
execFileSync(
    join(root, 'node_modules', '.bin', 'tailwindcss'),
    ['-c', join(root, 'tailwind.config.js'), '-i', join(root, 'resources/css/app.css'), '-o', cssOut, '--minify'],
    { cwd: root, stdio: 'pipe' },
);

const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import Page from '${join(root, 'tests/js/fixtures/cookieNoticeFixedPage.jsx')}';
     window.route = (name) => '/__route__/' + name;
     const q = new URLSearchParams(location.search);
     // LF-1424 — \`?conversas\`: um histórico CHEIO (25 conversas, e cada uma
     // abre com 60 mensagens), servido por um axios falso. Sem utilizador a
     // Mida não pede a lista e a gaveta ficava vazia — e o que se mede é
     // justamente que uma lista (ou conversa) comprida não empurra o compositor.
     if (q.has('conversas')) {
         const conversas = Array.from({ length: 25 }, (_, i) => ({ id: i + 1, title: 'Conversa de teste ' + (i + 1) }));
         const mensagens = Array.from({ length: 60 }, (_, i) => ({
             id: 'm' + i,
             role: i % 2 ? 'assistant' : 'user',
             content: 'Mensagem ' + (i + 1) + ' ' + 'texto '.repeat(5 + (i % 7) * 6),
         }));
         const ok = (data) => Promise.resolve({ data });
         window.axios = {
             get: (url) => (Number.isInteger(Number(url.split('/').pop()))
                 ? ok({ conversation: { id: Number(url.split('/').pop()) }, messages: mensagens })
                 : ok({ conversations: conversas })),
             post: () => ok({ conversation: { id: 99 } }),
         };
     }
     createRoot(document.getElementById('app')).render(
         <Page comToast={q.has('toast')} utilizador={q.has('conversas') ? 1 : undefined} />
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

// Por HTTP: o cookie de consentimento decide se o aviso aparece, e em
// `about:blank` não há cookies. Tudo o resto (a Mida pergunta por mensagens
// proactivas, a imagem do botão) recebe um 404 vazio.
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

const browser = await abrirBrowser();

if (!browser) {
    console.error('ERRO: não há Chromium nem Chrome para correr o teste de layout. ESTE TESTE NÃO CORREU.');
    servidor.close();
    process.exit(1);
}

const AVISO = '[role="dialog"][aria-labelledby="cookie-consent-title"]';
const MIDA = 'button[aria-label="Abrir assistente Mida"]';
const TOAST = '[data-sonner-toast]';
const COMPOSITOR = 'textarea[placeholder="Escreva a sua mensagem…"]';

async function abrir(largura, altura, { comToast = false, semAviso = false, conversas = false } = {}) {
    const page = await browser.newPage({ viewport: { width: largura, height: altura } });
    const query = [comToast && 'toast=1', conversas && 'conversas=1'].filter(Boolean).join('&');
    await page.goto(query ? `${urlBase}?${query}` : urlBase, { waitUntil: 'load' });
    await page.waitForSelector(AVISO);
    await page.waitForSelector(MIDA);
    if (semAviso) {
        await page.getByRole('button', { name: 'Rejeitar não essenciais' }).click();
        await page.waitForSelector(AVISO, { state: 'detached' });
    }
    if (comToast) await page.waitForSelector(TOAST);
    // Assentar: o ResizeObserver do aviso publica a altura e o toast entra.
    await page.waitForTimeout(700);

    return page;
}

let passed = 0;
async function test(name, fn) {
    await fn();
    passed++;
    console.log('  ok -', name);
}

// ---------------------------------------------------------------------------
// 1. Toast × botão da Mida
// ---------------------------------------------------------------------------

function medirToast(page) {
    return page.evaluate(({ MIDA, TOAST }) => {
        const botao = document.querySelector(MIDA);
        const toast = document.querySelector(TOAST);
        const b = botao.getBoundingClientRect();
        const t = toast.getBoundingClientRect();
        const noCentro = document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2);

        return {
            b: { left: b.left, right: b.right, top: b.top, bottom: b.bottom },
            t: { left: t.left, right: t.right, top: t.top, bottom: t.bottom, height: t.height },
            quemResponde:
                noCentro === botao || botao.contains(noCentro)
                    ? 'mida'
                    : noCentro?.closest('[data-sonner-toast]')
                      ? 'toast'
                      : noCentro?.tagName.toLowerCase(),
        };
    }, { MIDA, TOAST });
}

for (const [largura, altura] of [[390, 844], [1366, 768]]) {
    for (const semAviso of [true, false]) {
        const nome = `${largura}×${altura} ${semAviso ? 'sem' : 'com'} aviso`;
        await test(`${nome}: com um toast à vista, o centro do botão da Mida devolve a Mida`, async () => {
            const page = await abrir(largura, altura, { comToast: true, semAviso });
            const m = await medirToast(page);
            console.log(
                `     mida ${Math.round(m.b.left)}–${Math.round(m.b.right)} × ${Math.round(m.b.top)}–${Math.round(m.b.bottom)} / ` +
                    `toast ${Math.round(m.t.left)}–${Math.round(m.t.right)} × ${Math.round(m.t.top)}–${Math.round(m.t.bottom)} / ` +
                    `centro da Mida → ${m.quemResponde}`,
            );

            // Âncora positiva: o toast está pintado E partilha a coluna do
            // botão (os intervalos horizontais sobrepõem-se). Sem isto, um
            // toast noutro canto passaria o teste sem provar nada.
            assert.ok(m.t.height > 20, 'o toast está à vista');
            assert.ok(
                m.t.left < m.b.right && m.t.right > m.b.left,
                'o toast está na mesma coluna do botão da Mida (senão não há colisão a medir)',
            );

            assert.strictEqual(m.quemResponde, 'mida', `o centro da Mida devolve "${m.quemResponde}" — o toast tapa-a`);
            assert.ok(m.t.bottom <= m.b.top, `o toast (fundo ${m.t.bottom}) entra no botão da Mida (topo ${m.b.top})`);

            await page.close();
        });
    }
}

await test('com a Sheet da Mida aberta o botão sai e o toast volta ao fundo (sem folga permanente)', async () => {
    const page = await abrir(390, 844, { comToast: true, semAviso: true });
    const antes = await medirToast(page);
    const marcaAntes = await page.evaluate(() => document.documentElement.classList.contains('lf-mida-fab-open'));

    await page.locator(MIDA).click();
    await page.locator(COMPOSITOR).waitFor();
    await page.waitForTimeout(700);

    const depois = await page.evaluate((TOAST) => ({
        marca: document.documentElement.classList.contains('lf-mida-fab-open'),
        altura: document.documentElement.style.getPropertyValue('--lf-mida-fab-height'),
        toastFundo: document.querySelector(TOAST).getBoundingClientRect().bottom,
        distancia: window.innerHeight - document.querySelector(TOAST).getBoundingClientRect().bottom,
    }), TOAST);
    console.log(`     toast a ${Math.round(844 - antes.t.bottom)} px do fundo com o botão; ${Math.round(depois.distancia)} px com a Sheet aberta`);

    assert.strictEqual(marcaAntes, true, 'com o botão à vista o <html> está marcado');
    assert.strictEqual(depois.marca, false, 'a marca sai com o botão');
    assert.strictEqual(depois.altura, '', 'a altura publicada sai com o botão');
    // 16 px = a margem do próprio sonner até 600 px de largura.
    assert.ok(Math.abs(depois.distancia - 16) <= 1, `o toast devia voltar a 16 px do fundo, ficou a ${depois.distancia}`);

    await page.close();
});

// ---------------------------------------------------------------------------
// 2. Sheet da Mida com o aviso aberto
// ---------------------------------------------------------------------------
//
// Com a Sheet modal o Radix põe `pointer-events: none` no <body> (o aviso
// deixa de responder e o `elementFromPoint` atravessa-o). Para saber quem está
// PINTADO por cima no ponto do compositor, repõe-se `pointer-events` só para
// a medição e volta-se a tirar.

async function abrirSheet(page, personalizar) {
    if (personalizar) {
        await page.getByRole('button', { name: 'Personalizar' }).click();
        await page.waitForTimeout(300);
    }
    await page.locator(MIDA).click();
    await page.locator(COMPOSITOR).waitFor();
    await page.waitForTimeout(800); // animação de entrada da Sheet
}

function medirSheet(page) {
    return page.evaluate(({ AVISO, COMPOSITOR }) => {
        const ta = document.querySelector(COMPOSITOR);
        const sheet = ta.closest('[role="dialog"]');
        // A área de mensagens é a que fica imediatamente acima do compositor —
        // lida pela POSIÇÃO, não pela classe: no #407 a classe do piso mudou
        // para um invólucro que também contém o compositor, e uma medida pela
        // classe passou a ler invólucro (77 px) com as mensagens a 32 px.
        const mensagens = ta.closest('form').previousElementSibling;
        const titulo = sheet.querySelector('h2');
        const aviso = document.querySelector(AVISO);
        const s = sheet.getBoundingClientRect();
        const t = ta.getBoundingClientRect();
        const a = aviso.getBoundingClientRect();

        const pe = document.body.style.pointerEvents;
        document.body.style.pointerEvents = 'auto';
        // No FUNDO do compositor (3 px acima da aresta), não no centro: é a
        // parte que desce primeiro para a faixa do aviso.
        const noCompositor = document.elementFromPoint(t.left + t.width / 2, t.bottom - 3);
        document.body.style.pointerEvents = pe;

        return {
            sheetTopo: s.top,
            sheetAltura: s.height,
            sheetFundo: s.bottom,
            mensagens: mensagens.getBoundingClientRect().height,
            tituloFundo: titulo.getBoundingClientRect().bottom,
            cabecalhoFundo: titulo.closest('.lf-shrink-above-cookies').getBoundingClientRect().bottom,
            caixaTopo: t.top,
            caixaFundo: t.bottom,
            avisoTopo: a.top,
            // O piso da Sheet (app.css: --lf-fit-min = 12rem), em px desta página.
            pisoPx: Math.min(window.innerHeight, 12 * parseFloat(getComputedStyle(document.documentElement).fontSize)),
            avisoAltura: a.height,
            noCompositor: noCompositor === ta ? 'compositor' : noCompositor?.closest('[aria-labelledby="cookie-consent-title"]') ? 'aviso' : noCompositor?.tagName.toLowerCase(),
            janela: window.innerHeight,
        };
    }, { AVISO, COMPOSITOR });
}

// Os dois do cartão (390×600 e 390×700), o pior do aviso (390×600 com
// «Personalizar») e um telemóvel deitado, onde a faixa acima do aviso não
// chega para título + compositor + 40 % e é o piso que manda.
const CASOS_SHEET = [
    { largura: 390, altura: 600, personalizar: false, piso: false },
    { largura: 390, altura: 700, personalizar: false, piso: false },
    { largura: 390, altura: 600, personalizar: true, piso: false },
    { largura: 844, altura: 390, personalizar: false, piso: true },
    // LF-1424 — com a gaveta do histórico aberta (a partir de 640 px fica AO
    // LADO das mensagens e do compositor, não por cima): a gaveta não pode
    // roubar altura ao compositor nem ao piso das mensagens.
    { largura: 844, altura: 390, personalizar: false, piso: true, historico: true },
    // LF-1424 (revisão) — o mesmo, com o histórico CHEIO: 25 conversas na
    // gaveta e uma conversa de 60 mensagens aberta. Sem `contain: size` na
    // gaveta, o mínimo do invólucro passava a ser a lista inteira e o
    // compositor ia parar a 1037–1102 px, fora do ecrã. A 1366×768 também
    // (acima do piso: a Sheet acaba no aviso).
    { largura: 844, altura: 390, personalizar: false, piso: true, historico: true, conversas: true },
    { largura: 1366, altura: 768, personalizar: false, piso: false, historico: true, conversas: true, avisoBaixo: true },
];

for (const { largura, altura, personalizar, piso, historico = false, conversas = false, avisoBaixo = false } of CASOS_SHEET) {
    const nome = `${largura}×${altura}${personalizar ? ' com «Personalizar»' : ''}${historico ? ' com o histórico aberto' : ''}${conversas ? ' (25 conversas, 60 mensagens)' : ''}`;
    await test(`${nome}: a Sheet da Mida guarda ≥ 40 % para mensagens e o compositor fica por cima do aviso`, async () => {
        const page = await abrir(largura, altura, { conversas });
        await abrirSheet(page, personalizar);
        if (historico) {
            await page.getByRole('button', { name: 'Ver histórico de conversas' }).click();
            await page.getByRole('complementary', { name: 'Histórico de conversas' }).waitFor();
            await page.waitForTimeout(300);
        }
        if (conversas) {
            const gaveta = page.getByRole('complementary', { name: 'Histórico de conversas' });
            await gaveta.getByRole('button', { name: 'Conversa de teste 3', exact: true }).click();
            await page.getByText('Mensagem 60 ', { exact: false }).waitFor({ state: 'attached' });
            await page.waitForTimeout(300);
            // Âncora positiva: a gaveta está aberta com a lista inteira e a
            // conversa longa carregou — senão o caso mediria uma gaveta vazia.
            const cheio = await page.evaluate((COMPOSITOR) => {
                const ta = document.querySelector(COMPOSITOR);
                const aside = document.querySelector('aside[aria-label="Histórico de conversas"]');
                return {
                    conversas: aside ? aside.querySelectorAll('button[title]').length : 0,
                    mensagens: ta.closest('form').previousElementSibling.children.length,
                };
            }, COMPOSITOR);
            assert.deepStrictEqual(cheio, { conversas: 25, mensagens: 60 }, 'o histórico cheio está carregado');
        }
        const m = await medirSheet(page);
        console.log(
            `     sheet ${Math.round(m.sheetTopo)}–${Math.round(m.sheetFundo)} (altura ${Math.round(m.sheetAltura)}) / ` +
                `mensagens ${Math.round(m.mensagens)} (${Math.round((100 * m.mensagens) / m.sheetAltura)} %) / ` +
                `aviso desde ${Math.round(m.avisoTopo)} / compositor ${Math.round(m.caixaTopo)}–${Math.round(m.caixaFundo)} → ${m.noCompositor}`,
        );

        // Âncora positiva: o aviso está à vista e é grande o bastante para
        // apertar a Sheet (tira-lhe mais de um terço da janela).
        // Num ecrã largo o aviso é baixo (~110 px a 1366×768): aí a âncora é
        // ele estar à vista e a Sheet ser mais curta que a janela por causa dele.
        if (avisoBaixo) {
            assert.ok(m.avisoAltura > 50 && m.sheetAltura < m.janela - 50, `o aviso está à vista e encurta a Sheet (aviso ${m.avisoAltura}, Sheet ${m.sheetAltura})`);
        } else {
            assert.ok(m.avisoAltura > m.janela / 3, `o aviso está à vista e aperta (altura ${m.avisoAltura})`);
        }

        assert.ok(
            m.mensagens >= 0.4 * m.sheetAltura - 1,
            `a área de mensagens tem ${m.mensagens} px de uma Sheet de ${m.sheetAltura} (< 40 %)`,
        );
        assert.ok(m.tituloFundo <= m.cabecalhoFundo + 0.5, 'a linha do título (e o fecho) não é cortada');
        assert.ok(m.caixaTopo >= m.sheetTopo && m.caixaFundo <= m.sheetFundo + 0.5, 'o compositor está dentro da Sheet');
        assert.strictEqual(m.noCompositor, 'compositor', `no fundo do compositor está pintado "${m.noCompositor}"`);

        if (piso) {
            // O piso: a Sheet não encolheu até à faixa acima do aviso, ficou
            // mais alta e passou por cima dele.
            // Medido contra o piso e não com uma margem fixa: a altura do aviso
            // depende das fontes (macOS arm64 20/11: o aviso a 844×390 começa a
            // 187 px, não a 163, e a Sheet de 192 só o cobre 5 px — o +10 de
            // antes falhava lá com o comportamento certo).
            // Âncora: neste caso a faixa acima do aviso é mesmo mais baixa que o piso.
            assert.ok(m.avisoTopo < m.pisoPx - 1.5, `o caso tem de chegar ao piso (aviso desde ${m.avisoTopo}, piso ${m.pisoPx})`);
            assert.ok(Math.abs(m.sheetAltura - m.pisoPx) <= 1.5, `no piso a Sheet fica com o piso (${m.sheetAltura} vs ${m.pisoPx})`);
            assert.ok(m.sheetFundo > m.avisoTopo + 1.5, 'no piso a Sheet cobre o aviso em vez de encolher mais');
        } else {
            // Acima do piso nada muda face ao #377: a Sheet acaba onde o aviso
            // começa.
            assert.ok(Math.abs(m.sheetFundo - m.avisoTopo) <= 1.5, `a Sheet devia acabar no aviso (${m.sheetFundo} vs ${m.avisoTopo})`);
        }

        await page.close();
    });
}

// ---------------------------------------------------------------------------
// 3. Sheet da Mida SEM o aviso de cookies (LF-100368)
// ---------------------------------------------------------------------------
//
// Antes, o piso das mensagens e o cabeçalho que cede só valiam sob
// `html.lf-cookie-notice-open`. A 844×390 sem aviso o compositor ficava a 4 px
// do fundo da Sheet e as mensagens só tinham o padding (32 px).

function medirSheetSemAviso(page) {
    return page.evaluate((COMPOSITOR) => {
        const ta = document.querySelector(COMPOSITOR);
        const sheet = ta.closest('[role="dialog"]');
        const mensagens = ta.closest('form').previousElementSibling;
        const titulo = sheet.querySelector('h2');
        const s = sheet.getBoundingClientRect();
        const t = ta.getBoundingClientRect();
        return {
            avisoPresente: !!document.querySelector('[role="dialog"][aria-labelledby="cookie-consent-title"]'),
            marcaNoHtml: document.documentElement.classList.contains('lf-cookie-notice-open'),
            sheetAltura: s.height,
            sheetFundo: s.bottom,
            mensagens: mensagens.getBoundingClientRect().height,
            tituloFundo: titulo.getBoundingClientRect().bottom,
            cabecalhoFundo: titulo.closest('.lf-shrink-above-cookies').getBoundingClientRect().bottom,
            caixaTopo: t.top,
            caixaFundo: t.bottom,
        };
    }, COMPOSITOR);
}

// 390×844 já passava antes (há espaço de sobra): fica como guarda de regressão.
for (const [largura, altura] of [[844, 390], [1280, 520], [390, 844]]) {
    await test(`${largura}×${altura} sem aviso: a Sheet da Mida guarda ≥ 40 % para mensagens, o compositor cabe e «+ Nova conversa» fica clicável`, async () => {
        const page = await abrir(largura, altura, { semAviso: true });
        await abrirSheet(page, false);
        const m = await medirSheetSemAviso(page);
        console.log(
            `     sheet altura ${Math.round(m.sheetAltura)} / mensagens ${Math.round(m.mensagens)} (${Math.round((100 * m.mensagens) / m.sheetAltura)} %) / ` +
                `compositor ${Math.round(m.caixaTopo)}–${Math.round(m.caixaFundo)}`,
        );

        // Âncora: o estado é mesmo «sem aviso».
        assert.strictEqual(m.avisoPresente, false, 'o aviso de cookies foi fechado');
        assert.strictEqual(m.marcaNoHtml, false, 'html sem lf-cookie-notice-open');

        assert.ok(m.mensagens >= 0.4 * m.sheetAltura - 1, `a área de mensagens tem ${m.mensagens} px de uma Sheet de ${m.sheetAltura} (< 40 %)`);
        assert.ok(m.tituloFundo <= m.cabecalhoFundo + 0.5, 'a linha do título (e o fecho) não é cortada');
        assert.ok(m.caixaTopo >= 0 && m.caixaFundo <= m.sheetFundo - 8, `o compositor tem de ficar a ≥ 8 px do fundo da Sheet (fundo ${m.caixaFundo} vs ${m.sheetFundo})`);

        // Revisão: o cabeçalho que cede não pode esconder «+ Nova conversa»
        // (vem depois do avatar): a 844×390 o cabeçalho acabava a 169 e o botão
        // estava a 269.
        const nova = page.getByRole('button', { name: '+ Nova conversa' });
        await nova.waitFor();
        const caixa = await nova.boundingBox();
        assert.ok(caixa, '«+ Nova conversa» está no DOM e visível');
        assert.ok(caixa.y >= 0 && caixa.y + caixa.height <= m.sheetFundo, `«+ Nova conversa» fica dentro da Sheet (${caixa.y}–${caixa.y + caixa.height} vs ${m.sheetFundo})`);
        assert.ok(caixa.y + caixa.height <= m.cabecalhoFundo + 0.5, `«+ Nova conversa» não é cortado pelo cabeçalho (fundo ${caixa.y + caixa.height} vs cabeçalho ${m.cabecalhoFundo})`);
        await nova.click({ trial: true, timeout: 2000 }); // visível, estável, a receber eventos

        await page.close();
    });
}

await browser.close();
servidor.close();

console.log(`\n${passed} testes passaram.`);
