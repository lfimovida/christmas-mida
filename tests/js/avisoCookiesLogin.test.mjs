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
// Ronda 3 (revisão do #720): o aviso desce a página até o FORMULÁRIO inteiro
// ficar acima dele, e nunca para lá do topo do formulário — os campos nunca
// saem pelo cimo (a 844×390 a ronda 2 deixava o email em −95). Onde formulário
// e aviso não cabem juntos, o topo fica à vista e «Entrar» alcança-se a
// deslizar. E a página é do visitante: depois de ele deslizar (ou com um campo
// em foco) uma mudança de altura da janela já não a mexe. Também aqui: a 1.ª
// notificação de /notificacoes (página real) e uma página sem marca, que fica
// em scrollY 0.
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
     import Notificacoes from '${join(root, 'tests/js/fixtures/notificationsPage.jsx')}';
     import CookieConsentBanner from '${join(root, 'resources/js/Components/CookieConsent/CookieConsentBanner.jsx')}';
     window.route = (name) => '/__route__/' + name;
     // Uma visita do Inertia, pela ordem do Inertia 1.2: repõe o scroll a 0,
     // dispara inertia:navigate e só depois o React pinta a página nova.
     import { useState } from 'react';
     import NotificationsIndex from '${join(root, 'resources/js/Pages/Notifications/Index.jsx')}';
     const notificacoes = { data: [{ id: 'n1', read_at: null, created_at: new Date().toISOString(), data: { type: 'policy_payment_at_risk', data: { count: 3 } } }], links: [] };
     function Visitas() {
         const [pagina, setPagina] = useState(new URLSearchParams(location.search).get('de'));
         window.__INERTIA_PAGE__ = { component: pagina };
         // \`pintura\`: quando o React pinta a página nova depois do evento —
         // 'logo' (tarefa seguinte), 'frame' (depois da 1.ª pintura do browser,
         // antes da 2.ª), 'tarde' (100 ms: depois das duas pinturas) e
         // 'muito-tarde' (400 ms: depois da repetição dos 300 ms).
         window.__visitar = (componente, pintura = 'logo') => {
             window.scrollTo(0, 0);
             document.dispatchEvent(new CustomEvent('inertia:navigate', { detail: { page: { component: componente } } }));
             const pintar = () => {
                 window.__INERTIA_PAGE__ = { component: componente };
                 setPagina(componente);
             };
             if (pintura === 'frame') requestAnimationFrame(pintar);
             else if (pintura === 'tarde') setTimeout(pintar, 100);
             else if (pintura === 'muito-tarde') setTimeout(pintar, 400);
             else pintar();
         };
         return (
             <>
                 {pagina === 'Auth/Login' && <Login canResetPassword />}
                 {pagina === 'Notifications/Index' && <NotificationsIndex auth={{ user: { name: 'Utilizador Teste', roles: ['Consultant'] } }} notifications={notificacoes} />}
                 {pagina === 'Homepage' && <div style={{ height: '2000px' }}>Página inicial, sem marca</div>}
                 <CookieConsentBanner />
             </>
         );
     }
     const paginas = {
         '/visitas': () => <Visitas />,
         '/': () => <><Login canResetPassword /><CookieConsentBanner /></>,
         '/notificacoes': () => <Notificacoes />,
         // Uma página comprida sem nada marcado: o aviso não a pode mexer.
         '/sem-marca': () => <><div style={{ height: '2000px' }}>Conteúdo</div><CookieConsentBanner /></>,
     };
     const Pagina = paginas[location.pathname];
     createRoot(document.getElementById('app')).render(<Pagina />);`,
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
    if (['/', '/notificacoes', '/sem-marca'].includes(req.url.split('?')[0]) || req.url.startsWith('/visitas?')) {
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
const AVISO = '[role="dialog"][aria-labelledby="cookie-consent-title"]';
const GAP = 8; // KEEP_ABOVE_GAP do CookieConsentBanner

async function abrir(largura, altura, caminho = '/') {
    const page = await browser.newPage({ viewport: { width: largura, height: altura } });
    await page.goto(urlBase + caminho.slice(1), { waitUntil: 'load' });
    await page.waitForSelector(AVISO);
    // Assentar: a descida repete-se 300 ms depois de o aviso aparecer.
    await page.waitForTimeout(500);

    return page;
}

const scrollY = (page) => page.evaluate(() => Math.round(window.scrollY));

try {
    // Janelas do cartão (681, 768) e as das duas revisões: 821–880 de altura
    // (o aviso volta a ser alto fora da janela estreita de 800 px), larguras
    // de 640–1023, telemóvel e telemóvel deitado (onde formulário e aviso não
    // cabem juntos).
    const JANELAS = [
        [1366, 681], [1366, 768], [1280, 720], [1440, 800], [1024, 768], [1440, 900], [1920, 900],
        [1366, 821], [1366, 850], [1366, 860], [1280, 850], [1536, 864], [1470, 835], [1512, 860], [1024, 821], [1366, 880],
        [800, 600], [640, 700], [390, 664], [375, 667], [360, 640],
        [844, 390], [740, 360], [667, 375], [390, 480],
    ];

    // Mede os campos e o bloco do botão: centro e cantos de cada um.
    const medir = (page) =>
        page.evaluate(() => {
            const aviso = document.querySelector('[role="dialog"][aria-labelledby="cookie-consent-title"]');
            const form = document.querySelector('form');
            const alvos = {
                email: document.querySelector('#email'),
                palavraPasse: document.querySelector('#password'),
                botao: document.querySelector('button[type="submit"]'),
                ligacao: [...document.querySelectorAll('a')].find((a) => /Esqueci/.test(a.textContent)),
            };
            const avisoTopo = aviso.getBoundingClientRect().top;
            const f = form.getBoundingClientRect();
            const resultado = {
                avisoTopo: Math.round(avisoTopo),
                formTopo: Math.round(f.top),
                formAltura: Math.round(f.height),
                marcado: form.hasAttribute('data-lf-keep-above-cookies'),
                tapado: {},
            };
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
                resultado.tapado[nome] = [];
                for (const [ponto, [x, y]] of Object.entries(pontos)) {
                    const e = document.elementFromPoint(x, y);
                    if (!e || aviso.contains(e)) resultado.tapado[nome].push(ponto);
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
            const page = await abrir(largura, altura);
            if (personalizar) {
                await page.getByRole('button', { name: 'Personalizar' }).click();
                await page.waitForTimeout(300);
            }

            const medida = await medir(page);
            const rotulo = `${largura}×${altura}${personalizar ? ' com «Personalizar»' : ''}`;
            const cabe = medida.formAltura <= medida.avisoTopo - 2 * GAP;

            console.log(
                `     ${rotulo}: scrollY ${await scrollY(page)}, email ${medida.email}, botão ${medida.botao}, ` +
                    `aviso ${medida.avisoTopo}, formulário ${medida.formAltura} px (${cabe ? 'cabe' : 'não cabe'})`,
            );
            assert.ok(medida.marcado, 'o formulário inteiro leva a marca data-lf-keep-above-cookies');

            // Os campos nunca saem pelo cimo nem ficam por baixo do aviso.
            assert.ok(medida.email[0] >= 0, `a ${rotulo} o email saiu pelo cimo (topo ${medida.email[0]})`);
            assert.deepStrictEqual(medida.tapado.email, [], `a ${rotulo} o email está tapado em: ${medida.tapado.email}`);
            if (cabe) {
                for (const nome of ['palavraPasse', 'botao', 'ligacao']) {
                    assert.deepStrictEqual(medida.tapado[nome], [], `a ${rotulo} ${nome} está tapado em: ${medida.tapado[nome]}`);
                }
                passed++;
                console.log(`  ok - campos, «Entrar» e «Esqueci-me…» livres em repouso a ${rotulo}`);
            } else {
                // Não cabe: o topo do formulário fica à vista (no máximo a
                // GAP px do cimo) e «Entrar» alcança-se a deslizar.
                assert.ok(medida.formTopo >= 0 && medida.formTopo <= GAP, `a ${rotulo} o topo do formulário devia estar no cimo (veio ${medida.formTopo})`);
                await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
                const noFundo = await medir(page);
                assert.deepStrictEqual(noFundo.tapado.botao, [], `a ${rotulo}, no fundo da página, «Entrar» continua tapado: ${noFundo.tapado.botao}`);
                passed++;
                console.log(`  ok - a ${rotulo} o email fica à vista e «Entrar» alcança-se a deslizar`);
            }
            await page.close();
        }
    }

    // Depois de o visitante deslizar a página é dele: a barra do endereço do
    // telemóvel (56 px) e uma mudança no conteúdo não a mexem (a ronda 2
    // levava o /notificacoes de 0 a 153 e de 0 a 97).
    for (const [caminho, largura, altura] of [['/', 390, 664], ['/', 844, 390], ['/notificacoes', 390, 664]]) {
        for (const como of ['roda', 'barra']) {
            const page = await abrir(largura, altura, caminho);
            assert.ok((await scrollY(page)) > 0, `a ${largura}×${altura} em ${caminho} o aviso devia ter descido a página`);
            if (como === 'roda') {
                await page.mouse.move(largura / 2, 30);
                await page.mouse.wheel(0, -2000);
            } else {
                // Barra de deslocamento, âncora: um scroll sem roda nem toque.
                await page.evaluate(() => window.scrollTo(0, 0));
            }
            await page.waitForTimeout(300);
            assert.strictEqual(await scrollY(page), 0, 'o visitante voltou ao topo');
            await page.setViewportSize({ width: largura, height: altura - 56 });
            await page.waitForTimeout(400);
            assert.strictEqual(await scrollY(page), 0, `a barra do endereço (−56 px) mexeu a página (${caminho}, ${como})`);
            await page.setViewportSize({ width: largura, height: altura });
            await page.evaluate(() => {
                const d = document.createElement('div');
                d.style.height = '5px';
                document.querySelector('#app').prepend(d);
            });
            await page.waitForTimeout(400);
            assert.strictEqual(await scrollY(page), 0, `5 px de conteúdo novo mexeram a página (${caminho}, ${como})`);
            // O que desceria a página se ela ainda fosse do aviso: o aviso a
            // mudar de altura («Personalizar» — dentro do aviso, por isso o
            // clique não conta como mexer na página). Sem a paragem (roda ou
            // scroll alheio) isto descia.
            await page.getByRole('button', { name: 'Personalizar' }).click();
            await page.waitForTimeout(400);
            assert.strictEqual(await scrollY(page), 0, `«Personalizar» depois de o visitante deslizar mexeu a página (${caminho}, ${como})`);
            passed++;
            console.log(`  ok - ${caminho} a ${largura}×${altura}: depois de o visitante deslizar (${como}) nada a mexe`);
            await page.close();
        }
    }

    // Um campo em foco (o teclado do telemóvel encolhe a janela): a página não
    // se mexe e o campo não sai pelo cimo (a ronda 2 levava o email a −129).
    for (const [largura, altura, teclado] of [[390, 664, 300], [390, 844, 330], [844, 390, 150]]) {
        const page = await abrir(largura, altura);
        await page.focus('#email'); // sem rato: só o foco
        const antes = await scrollY(page);
        await page.setViewportSize({ width: largura, height: altura - teclado });
        await page.waitForTimeout(400);
        const depois = await scrollY(page);
        const topo = await page.evaluate(() => Math.round(document.querySelector('#email').getBoundingClientRect().top));
        assert.ok(depois <= antes, `com o email em foco a página desceu (${antes} → ${depois})`);
        assert.ok(topo >= 0, `com o email em foco ele saiu pelo cimo (topo ${topo})`);
        passed++;
        console.log(`  ok - ${largura}×${altura} com o email em foco e −${teclado} px: scrollY ${antes} → ${depois}, email a ${topo}`);
        await page.close();
    }

    // /notificacoes (página real, AuthenticatedLayout real): a 1.ª notificação
    // fica acima do aviso e recebe o elementFromPoint.
    for (const [largura, altura] of [[390, 664], [375, 667], [360, 640], [390, 844], [1366, 681], [844, 390]]) {
        const page = await abrir(largura, altura, '/notificacoes');
        const m = await page.evaluate((AVISO) => {
            const linha = document.querySelector('[data-lf-keep-above-cookies]');
            const aviso = document.querySelector(AVISO);
            const r = linha.getBoundingClientRect();
            const livre = (x, y) => linha.contains(document.elementFromPoint(x, y));
            return {
                topo: Math.round(r.top),
                fundo: Math.round(r.bottom),
                avisoTopo: Math.round(aviso.getBoundingClientRect().top),
                centro: livre(r.left + r.width / 2, r.top + r.height / 2),
                cima: livre(r.left + 12, r.top + 6),
                baixo: livre(r.left + r.width / 2, r.bottom - 3),
            };
        }, AVISO);
        console.log(`     /notificacoes ${largura}×${altura}: scrollY ${await scrollY(page)}, 1.ª ${m.topo}–${m.fundo}, aviso ${m.avisoTopo}`);
        assert.ok(m.topo >= 0, `a 1.ª notificação saiu pelo cimo (${m.topo})`);
        assert.ok(m.centro && m.cima && m.baixo, `a ${largura}×${altura} a 1.ª notificação está tapada pelo aviso`);
        passed++;
        console.log(`  ok - /notificacoes a ${largura}×${altura}: a 1.ª notificação está acima do aviso`);
        await page.close();
    }

    // Uma visita do Inertia de uma página marcada para uma sem marca (login
    // com sucesso → /pagina-inicial, /notificacoes → /pagina-inicial): a
    // página nova nasce em scrollY 0 (a ronda 3 descia-a 209 px a 390×664 a
    // medir o formulário que se estava a deixar).
    // A pintura chega em alturas diferentes: com ela depois da 1.ª pintura do
    // browser, uma só espera de um frame mede a página velha; com ela depois
    // das duas (ou dos 300 ms), só o teste do elemento antigo a salva.
    for (const pintura of ['logo', 'frame', 'tarde', 'muito-tarde'])
    for (const de of ['Auth/Login', 'Notifications/Index']) {
        for (const [largura, altura] of [[390, 664], [800, 600], [844, 390]]) {
            const page = await browser.newPage({ viewport: { width: largura, height: altura } });
            await page.goto(`${urlBase}visitas?de=${de}`, { waitUntil: 'load' });
            await page.waitForSelector(AVISO);
            await page.waitForTimeout(500);
            assert.ok((await scrollY(page)) > 0, `a ${largura}×${altura} ${de} devia ter descido (âncora)`);
            await page.evaluate((pintura) => window.__visitar('Homepage', pintura), pintura);
            await page.waitForTimeout(700);
            assert.strictEqual(await scrollY(page), 0, `${de} → página inicial a ${largura}×${altura} (pintura ${pintura}) nasceu descida`);
            // E de volta a uma página marcada: desce outra vez.
            await page.evaluate((de) => window.__visitar(de), de);
            await page.waitForTimeout(500);
            assert.ok((await scrollY(page)) > 0, `de volta a ${de} a ${largura}×${altura} o aviso devia descer outra vez`);
            passed++;
            console.log(`  ok - ${de} → página inicial a ${largura}×${altura} (pintura ${pintura}) fica em scrollY 0, e de volta desce`);
            await page.close();
        }
    }

    // O 1.º carregamento: o Inertia repõe o scroll a 0 e dispara
    // inertia:navigate para a página que JÁ está pintada, muitas vezes depois
    // de o aviso aparecer. Não é uma mudança de página: o formulário tem de
    // descer na mesma (medido na ronda 5: sem isto o login a 390×664 ficava em
    // 0 em 3 de 4 carregamentos).
    for (const de of ['Auth/Login', 'Notifications/Index']) {
        for (const [largura, altura] of [[390, 664], [844, 390]]) {
            const page = await browser.newPage({ viewport: { width: largura, height: altura } });
            await page.goto(`${urlBase}visitas?de=${de}`, { waitUntil: 'load' });
            await page.waitForSelector(AVISO);
            await page.evaluate((de) => {
                window.scrollTo(0, 0);
                document.dispatchEvent(new CustomEvent('inertia:navigate', { detail: { page: { component: de } } }));
            }, de);
            await page.waitForTimeout(600);
            assert.ok((await scrollY(page)) > 0, `${de} a ${largura}×${altura}: o navigate do 1.º carregamento deixou a página por descer`);
            passed++;
            console.log(`  ok - ${de} a ${largura}×${altura}: o navigate do 1.º carregamento não impede a descida`);
            await page.close();
        }
    }

    // Sem marca o aviso não mexe na página.
    for (const [largura, altura] of [[390, 664], [800, 600], [1366, 681]]) {
        const page = await abrir(largura, altura, '/sem-marca');
        assert.strictEqual(await scrollY(page), 0, `a ${largura}×${altura} uma página sem marca desceu`);
        passed++;
        console.log(`  ok - página sem marca a ${largura}×${altura} fica em scrollY 0`);
        await page.close();
    }

    // Sem aviso a página volta ao seu espaçamento normal: nada de compactação
    // permanente.
    const page = await browser.newPage({ viewport: { width: 1366, height: 681 } });
    await page.goto(urlBase, { waitUntil: 'load' });
    await page.waitForSelector(AVISO);
    await page.getByRole('button', { name: 'Rejeitar não essenciais' }).click();
    await page.waitForSelector(AVISO, { state: 'detached' });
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
