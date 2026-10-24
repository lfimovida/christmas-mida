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
    for (const altura of [681, 768]) {
        const page = await browser.newPage({ viewport: { width: 1366, height: altura } });
        await page.goto(urlBase, { waitUntil: 'load' });
        await page.waitForSelector('[role="dialog"][aria-labelledby="cookie-consent-title"]');
        await page.waitForTimeout(150);

        const medida = await page.evaluate(() => {
            const botao = document.querySelector('button[type="submit"]');
            const aviso = document.querySelector('[role="dialog"][aria-labelledby="cookie-consent-title"]');
            const r = botao.getBoundingClientRect();
            // 6 px para dentro: o botão é uma pílula e o canto geométrico
            // exacto cai fora da forma, no fundo da página.
            const pontos = {
                centro: [r.left + r.width / 2, r.top + r.height / 2],
                cimaEsq: [r.left + 6, r.top + 6],
                baixoEsq: [r.left + 6, r.bottom - 6],
                baixoMeio: [r.left + r.width / 2, r.bottom - 2],
            };
            const tapado = {};
            for (const [nome, [x, y]] of Object.entries(pontos)) {
                const e = document.elementFromPoint(x, y);
                tapado[nome] = !e || aviso.contains(e);
            }

            return { topo: Math.round(r.top), fundo: Math.round(r.bottom), avisoTopo: Math.round(aviso.getBoundingClientRect().top), tapado };
        });

        console.log(`     ${altura} px: botão ${medida.topo}–${medida.fundo}, aviso ${medida.avisoTopo}`);

        assert.ok(medida.topo >= 0, `a ${altura} px o botão começa fora do ecrã (${medida.topo})`);
        assert.ok(
            medida.fundo <= medida.avisoTopo,
            `a ${altura} px o botão (${medida.topo}–${medida.fundo}) acaba por baixo do topo do aviso (${medida.avisoTopo})`,
        );
        for (const [nome, tapado] of Object.entries(medida.tapado)) {
            assert.ok(!tapado, `a ${altura} px o ponto «${nome}» do botão devolve o aviso (ou nada) no elementFromPoint`);
        }

        passed++;
        console.log(`  ok - botão «Entrar» livre em repouso a 1366×${altura}`);
        await page.close();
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
} finally {
    await browser.close();
    servidor.close();
}

console.log(`\n${passed} testes passaram`);
