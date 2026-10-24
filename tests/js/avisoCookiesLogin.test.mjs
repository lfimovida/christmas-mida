// LF-100354 — o aviso de cookies não pode tapar o botão «Entrar» em repouso.
//
// A reserva da LF-100296 encolhe o `min-h-screen`, mas a página de início de
// sessão não é curta: o botão fica em 640–686 px e o documento passa os 681 px
// de um portátil, por isso o conteúdo é que manda na altura e o botão nascia
// por baixo do aviso (a 572 px) e meio fora do ecrã. A correcção compacta o
// topo da página enquanto o aviso está aberto (app.css, LF-100354).
//
// Teste de layout em browser real com a página REAL (Login.jsx + LoginLayout)
// e o CSS compilado do projeto. Mede o que o cartão mediu: `elementFromPoint`
// no centro e nos cantos do botão, em repouso, a 1366×681 e 1366×768.
//
// Correr: `node tests/js/avisoCookiesLogin.test.mjs`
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

const dir = bundleDir('cookie-login-');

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
     import Login from '${join(root, 'resources/js/Pages/Auth/Login.jsx')}';
     import CookieConsentBanner from '${join(root, 'resources/js/Components/CookieConsent/CookieConsentBanner.jsx')}';
     window.route = (name) => '/__route__/' + name;
     createRoot(document.getElementById('app')).render(
         <>
             <Login canResetPassword />
             <CookieConsentBanner />
         </>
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
    alias: {
        '@': join(root, 'resources/js'),
        '@inertiajs/react': join(root, 'tests/js/fixtures/inertiaBrowserStub.jsx'),
    },
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl' },
});

const html = `<!doctype html><html><head><meta charset="utf-8">
<style>${readFileSync(cssOut, 'utf8')}</style>
</head><body><div id="app"></div><script>${readFileSync(bundle, 'utf8')}</script></body></html>`;

// Por HTTP: sem origem não há `document.cookie`, e é o cookie de consentimento
// que decide se o aviso aparece.
const servidor = createServer((req, res) => {
    if (req.url === '/') {
        res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
        res.end(html);
        return;
    }
    res.writeHead(404);
    res.end();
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

let passed = 0;

try {
    // Janelas do cartão (681, 768) e as que a revisão apanhou: 821–880 de
    // altura (o aviso volta a ser alto fora da janela estreita de 800 px, e um
    // limiar de CSS acabava em 820), larguras de 640–1023 e telemóvel baixo.
    const JANELAS = [
        [1366, 681], [1366, 768], [1280, 720], [1440, 800], [1024, 768], [1440, 900], [1920, 900],
        [1366, 821], [1366, 860], [1280, 850], [1536, 864], [1470, 835], [1512, 860], [1024, 821], [1366, 880],
        [800, 600], [640, 700], [390, 664], [360, 640],
    ];

    // Mede o bloco do botão: «Esqueci-me…» e «Entrar», centro e cantos.
    const medir = (page) =>
        page.evaluate(() => {
            const aviso = document.querySelector('[role="dialog"][aria-labelledby="cookie-consent-title"]');
            const alvos = {
                botao: document.querySelector('button[type="submit"]'),
                ligacao: [...document.querySelectorAll('a')].find((a) => /Esqueci/.test(a.textContent)),
            };
            const resultado = { avisoTopo: Math.round(aviso.getBoundingClientRect().top), tapado: [] };
            for (const [nome, el] of Object.entries(alvos)) {
                const r = el.getBoundingClientRect();
                // 6 px para dentro: o botão é uma pílula e o canto geométrico
                // exacto cai fora da forma, no fundo da página.
                const pontos = {
                    centro: [r.left + r.width / 2, r.top + r.height / 2],
                    cimaEsq: [r.left + 6, r.top + 6],
                    cimaDir: [r.right - 6, r.top + 6],
                    baixoMeio: [r.left + r.width / 2, r.bottom - 2],
                };
                for (const [ponto, [x, y]] of Object.entries(pontos)) {
                    const e = document.elementFromPoint(x, y);
                    if (!e || aviso.contains(e)) resultado.tapado.push(`${nome}/${ponto}`);
                }
                resultado[nome] = [Math.round(r.top), Math.round(r.bottom)];
            }

            return resultado;
        });

    for (const [largura, altura] of JANELAS) {
        // «Personalizar» abre as categorias e o aviso chega a ocupar quase a
        // janela toda (a 800×600 o topo dele fica a 32 px, a 640×700 a 65 px): aí não há faixa
        // livre por cima de que se possa falar, e é uma escolha explícita do
        // visitante. Mede-se nas janelas de 1024 px de largura ou mais.
        for (const personalizar of largura >= 1024 ? [false, true] : [false]) {
            const page = await browser.newPage({ viewport: { width: largura, height: altura } });
            await page.goto(urlBase, { waitUntil: 'load' });
            await page.waitForSelector('[role="dialog"][aria-labelledby="cookie-consent-title"]');
            if (personalizar) {
                await page.getByRole('button', { name: 'Personalizar' }).click();
            }
            // Assentar: o Inertia repõe o scroll a 0 depois da 1.ª pintura.
            await page.waitForTimeout(500);

            const medida = await medir(page);
            const rotulo = `${largura}×${altura}${personalizar ? ' com «Personalizar»' : ''}`;

            console.log(`     ${rotulo}: botão ${medida.botao}, aviso ${medida.avisoTopo}`);
            assert.deepStrictEqual(
                medida.tapado,
                [],
                `a ${rotulo} o elementFromPoint devolve o aviso (ou nada) em: ${medida.tapado.join(', ')}`,
            );

            passed++;
            console.log(`  ok - «Entrar» e «Esqueci-me…» livres em repouso a ${rotulo}`);
            await page.close();
        }
    }

    // Sem aviso a página volta ao seu espaçamento normal: nada de compactação
    // permanente.
    const page = await browser.newPage({ viewport: { width: 1366, height: 681 } });
    await page.goto(urlBase, { waitUntil: 'load' });
    await page.waitForSelector('[role="dialog"][aria-labelledby="cookie-consent-title"]');
    await page.getByRole('button', { name: 'Rejeitar não essenciais' }).click();
    await page.waitForSelector('[role="dialog"][aria-labelledby="cookie-consent-title"]', { state: 'detached' });
    const topoSemAviso = await page.evaluate(() => document.querySelector('.lf-login-compact-above-cookies').getBoundingClientRect().top
        + parseFloat(getComputedStyle(document.querySelector('.lf-login-compact-above-cookies')).paddingTop));
    assert.strictEqual(topoSemAviso, 80, `com a escolha feita o recuo de cima volta a 80 px (veio ${topoSemAviso})`);
    passed++;
    console.log('  ok - dispensado o aviso, o recuo de cima volta ao normal');
    await page.close();
    // /notificacoes: a 1.ª notificação mostrada leva a marca que o aviso usa para
    // descer a página até ela ficar acima dele (medido em Chrome a 390×664,
    // 375×667 e 360×640 na aplicação; a página real precisa do layout
    // autenticado, por isso aqui só se guarda a marca).
    const fonteNotificacoes = readFileSync(join(root, 'resources/js/Pages/Notifications/Index.jsx'), 'utf8');
    assert.ok(
        /notification\.id === firstShownId \? '' : undefined/.test(fonteNotificacoes) &&
            fonteNotificacoes.split('data-lf-keep-above-cookies').length - 1 === 2,
        'as notificações por ler e as lidas marcam a 1.ª mostrada com data-lf-keep-above-cookies',
    );
    passed++;
    console.log('  ok - /notificacoes marca a 1.ª notificação mostrada');
} finally {
    await browser.close();
    servidor.close();
}

console.log(`\n${passed} testes passaram`);
