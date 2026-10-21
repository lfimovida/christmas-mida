// LF-100327, caso 3 — a notificação do sininho não pode nascer por baixo do
// aviso de cookies.
//
// O sininho não tem painel: é uma ligação para /notificacoes. Na validação do
// #380, a 1366×681, a única notificação da página estava por baixo do aviso,
// que ficava com o clique: dois cliques na linha não dispararam o onClick. A
// causa era a soma de duas alturas: o herói do AuthenticatedLayout (450 px a
// partir de 1024 de largura) e o aviso (203 px). A correcção mexe nas duas,
// só em janelas largas e baixas (≥ 1024 × ≤ 800):
//   - o aviso fica compacto: texto e botões numa linha só;
//   - o herói fica com os 300 px que já tem nos ecrãs pequenos.
//
// Página REAL (Pages/Notifications/Index + AuthenticatedLayout) e aviso real,
// num Chromium do Playwright (nunca o Chrome partilhado). O Inertia é um stub
// que regista as visitas: é assim que se sabe se o clique chegou à página.
//
// Correr: `node tests/js/sininhoAvisoCookies.test.mjs`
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

const dir = bundleDir('sininho-');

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
     import Page from '${join(root, 'tests/js/fixtures/notificationsPage.jsx')}';
     window.route = (name) => '/__route__/' + name;
     createRoot(document.getElementById('app')).render(<Page />);`,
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

// Por HTTP: sem origem não há `document.cookie`, e é o cookie de
// consentimento que decide se o aviso aparece.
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

const AVISO = '[role="dialog"][aria-labelledby="cookie-consent-title"]';
const LINHA = 'div.cursor-pointer.border-l-4';

async function abrir(largura, altura) {
    const page = await browser.newPage({ viewport: { width: largura, height: altura } });
    await page.goto(urlBase, { waitUntil: 'load' });
    await page.waitForSelector(AVISO);
    await page.waitForSelector(LINHA);
    await page.waitForTimeout(500); // o ResizeObserver publica a altura do aviso

    return page;
}

function medir(page) {
    return page.evaluate(({ AVISO, LINHA }) => {
        const linha = document.querySelector(LINHA);
        const titulo = linha.querySelector('h3');
        const r = linha.getBoundingClientRect();
        const t = titulo.getBoundingClientRect();
        const a = document.querySelector(AVISO).getBoundingClientRect();
        const quem = (x, y) => {
            const el = document.elementFromPoint(x, y);
            if (el && linha.contains(el)) return 'linha';
            if (el?.closest('[aria-labelledby="cookie-consent-title"]')) return 'aviso';
            return el?.tagName.toLowerCase() ?? 'nada';
        };

        return {
            heroi: document.querySelector('header').getBoundingClientRect().height,
            linhaTopo: r.top,
            linhaFundo: r.bottom,
            avisoTopo: a.top,
            avisoAltura: a.height,
            noTitulo: quem(t.left + t.width / 2, t.top + t.height / 2),
            noCentro: quem(r.left + r.width / 2, r.top + r.height / 2),
            centro: { x: r.left + r.width / 2, y: r.top + r.height / 2 },
            marca: document.documentElement.classList.contains('lf-cookie-notice-open'),
        };
    }, { AVISO, LINHA });
}

let passed = 0;
async function test(name, fn) {
    await fn();
    passed++;
    console.log('  ok -', name);
}

// A referência: uma janela ALTA à mesma largura, onde nada muda.
const alta = await abrir(1366, 1000);
const ref = await medir(alta);
await alta.close();
console.log(`     referência 1366×1000: herói ${Math.round(ref.heroi)}, aviso ${Math.round(ref.avisoAltura)} px`);

// As medidas da validação do #380 (1366×681) e dois portáteis comuns.
for (const [largura, altura] of [[1366, 681], [1366, 768], [1280, 800]]) {
    await test(`${largura}×${altura}: a 1.ª notificação está acima do aviso e recebe o clique`, async () => {
        const page = await abrir(largura, altura);
        const m = await medir(page);
        console.log(
            `     herói ${Math.round(m.heroi)} / notificação ${Math.round(m.linhaTopo)}–${Math.round(m.linhaFundo)} / ` +
                `aviso desde ${Math.round(m.avisoTopo)} (altura ${Math.round(m.avisoAltura)}) / ` +
                `título → ${m.noTitulo}, centro → ${m.noCentro}`,
        );

        // Âncora positiva: o aviso está à vista e marcou o <html>.
        assert.ok(m.marca && m.avisoAltura > 60, 'o aviso está à vista');

        // As duas alavancas, cada uma medida contra a janela alta.
        assert.ok(
            m.avisoAltura < ref.avisoAltura - 40,
            `o aviso devia estar compacto (${m.avisoAltura} px; numa janela alta ${ref.avisoAltura})`,
        );
        // LF-100369 F1 — fora da página inicial o herói já não leva o
        // carrossel e fica compacto em QUALQUER janela (o /notificacoes mede
        // ~160 px nas duas). O que importa aqui é que não passe dos 300 px dos
        // ecrãs pequenos; o resto é o clique, medido abaixo.
        assert.ok(m.heroi <= 300 && m.heroi <= ref.heroi, `o herói devia ser compacto (${m.heroi} px; numa janela alta ${ref.heroi})`);

        assert.strictEqual(m.noTitulo, 'linha', `no título da notificação está "${m.noTitulo}"`);
        assert.strictEqual(m.noCentro, 'linha', `no centro da notificação está "${m.noCentro}"`);

        // O clique de um utilizador, no mesmo ponto: tem de chegar ao onClick
        // da página (que navega para a lista das apólices em risco).
        await page.mouse.click(m.centro.x, m.centro.y);
        const visitas = await page.evaluate(() => window.__VISITS__ || []);
        assert.strictEqual(visitas.length, 1, `o clique na notificação devia navegar (visitas: ${JSON.stringify(visitas)})`);
        assert.strictEqual(visitas[0].url, '/__route__/reminders.at-risk');

        await page.close();
    });
}

await test('numa janela alta o aviso e o herói ficam como estavam', async () => {
    // Âncora: o aviso na forma de sempre (texto por cima dos botões).
    // LF-100369 F1 — o herói de 450 px é só da página inicial (é o carrossel
    // que o enche); no /notificacoes, sem carrossel, é compacto também aqui.
    assert.ok(ref.heroi > 0 && ref.heroi <= 300, `herói compacto fora da página inicial, mediu ${ref.heroi}`);
    const page = await abrir(1366, 1000);
    const formaEmColuna = await page.evaluate((AVISO) => {
        const contentor = document.querySelector(AVISO).firstElementChild;
        return getComputedStyle(contentor).flexDirection;
    }, AVISO);
    assert.strictEqual(formaEmColuna, 'column', 'numa janela alta o aviso mantém texto por cima dos botões');
    await page.close();
});

await test('com «Personalizar» o aviso volta à forma em coluna, mesmo numa janela baixa', async () => {
    const page = await abrir(1366, 681);
    await page.getByRole('button', { name: 'Personalizar' }).click();
    await page.waitForTimeout(300);
    const direccao = await page.evaluate((AVISO) => {
        return getComputedStyle(document.querySelector(AVISO).firstElementChild).flexDirection;
    }, AVISO);
    // Âncora: as categorias estão mesmo abertas.
    assert.ok(await page.getByText('Estritamente Necessários', { exact: true }).isVisible(), 'as categorias estão abertas');
    assert.strictEqual(direccao, 'column', 'com as categorias abertas o aviso não fica numa linha');
    await page.close();
});

// Revisão do #392 — na forma compacta o grupo de botões encolhia: a 1024×800
// e a 1366×768 «Rejeitar não essenciais» partia em três linhas (80 px) e
// «Aceitar todos» em duas (60 px). Os dois botões de decisão têm de ter o
// mesmo tamanho (regra do DECISION_BUTTON: recusar não pode ser mais difícil
// do que aceitar). Mede-se contra a janela alta, onde cada rótulo cabe numa
// linha.
function botoesDeDecisao(page) {
    return page.evaluate((AVISO) => {
        const aviso = document.querySelector(AVISO);
        const alturaDe = (texto) =>
            [...aviso.querySelectorAll('button')].find((b) => b.textContent.trim() === texto)?.getBoundingClientRect().height ?? 0;

        return {
            direccao: getComputedStyle(aviso.firstElementChild).flexDirection,
            avisoAltura: aviso.getBoundingClientRect().height,
            rejeitar: alturaDe('Rejeitar não essenciais'),
            aceitar: alturaDe('Aceitar todos'),
        };
    }, AVISO);
}

const altaBotoes = await abrir(1366, 1000);
const refBotoes = await botoesDeDecisao(altaBotoes);
await altaBotoes.close();

for (const [largura, altura] of [[1024, 800], [1366, 768]]) {
    await test(`${largura}×${altura}: na forma compacta «Rejeitar» e «Aceitar» ficam numa linha e com o mesmo tamanho`, async () => {
        const page = await abrir(largura, altura);
        const b = await botoesDeDecisao(page);
        console.log(`     rejeitar ${b.rejeitar} px, aceitar ${b.aceitar} px (janela alta: ${refBotoes.rejeitar} / ${refBotoes.aceitar})`);

        // Âncoras: o aviso está mesmo na forma compacta, e na janela alta os
        // dois botões medem o mesmo (uma linha cada).
        assert.strictEqual(b.direccao, 'row', 'o aviso devia estar na forma compacta');
        assert.ok(refBotoes.rejeitar > 20 && refBotoes.rejeitar === refBotoes.aceitar, 'na janela alta os dois botões medem o mesmo');

        assert.strictEqual(b.rejeitar, refBotoes.rejeitar, `«Rejeitar não essenciais» partiu em várias linhas (${b.rejeitar} px)`);
        assert.strictEqual(b.aceitar, refBotoes.aceitar, `«Aceitar todos» partiu em várias linhas (${b.aceitar} px)`);
        // Com os rótulos inteiros quem cede é o texto; a forma compacta não
        // pode ficar mais alta do que a forma em coluna (a 1024 de largura,
        // sem o texto em `text-sm`, ficava com 217 px contra 203).
        assert.ok(
            b.avisoAltura < refBotoes.avisoAltura,
            `a forma compacta ficou mais alta do que a coluna (${b.avisoAltura} px; em coluna ${refBotoes.avisoAltura})`,
        );
        await page.close();
    });
}

// LF-100418 (resto da LF-100327) — no telemóvel o aviso (377 px a 390×844)
// tapava a 1.ª notificação: título e centro devolviam o aviso. Duas alavancas,
// só abaixo de 640 px e só com o aviso aberto: o herói desce ao mínimo de 180
// px (fica com a altura do conteúdo, 250) e os dois botões de decisão
// partilham uma linha. A 390×700 e abaixo o aviso continua a tapar: o limite
// de 62vh do aviso é quem manda aí, e a reserva do body deixa descer.
for (const [largura, altura] of [[390, 844], [414, 896]]) {
    await test(`${largura}×${altura}: a 1.ª notificação fica acima do aviso e recebe o clique`, async () => {
        const page = await abrir(largura, altura);
        const m = await medir(page);
        const b = await page.evaluate((AVISO) => {
            const botoes = [...document.querySelector(AVISO).querySelectorAll('button')];
            const r = (texto) => botoes.find((x) => x.textContent.trim() === texto).getBoundingClientRect();
            return { rejeitar: r('Rejeitar não essenciais'), aceitar: r('Aceitar todos') };
        }, AVISO);
        console.log(
            `     herói ${Math.round(m.heroi)} / notificação ${Math.round(m.linhaTopo)}–${Math.round(m.linhaFundo)} / ` +
                `aviso desde ${Math.round(m.avisoTopo)} (altura ${Math.round(m.avisoAltura)}) / ` +
                `título → ${m.noTitulo}, centro → ${m.noCentro}`,
        );

        // Âncora positiva: o aviso está à vista e marcou o <html>.
        assert.ok(m.marca && m.avisoAltura > 200, 'o aviso está à vista');

        // Os dois botões de decisão na mesma linha e com o mesmo tamanho.
        assert.strictEqual(Math.round(b.rejeitar.top), Math.round(b.aceitar.top), '«Rejeitar» e «Aceitar» na mesma linha');
        assert.strictEqual(b.rejeitar.height, b.aceitar.height, '«Rejeitar» e «Aceitar» com a mesma altura');
        assert.strictEqual(b.rejeitar.width, b.aceitar.width, '«Rejeitar» e «Aceitar» com a mesma largura');

        assert.ok(m.heroi < 300, `o herói devia encolher com o aviso aberto (${m.heroi} px)`);
        assert.strictEqual(m.noTitulo, 'linha', `no título da notificação está "${m.noTitulo}"`);
        assert.strictEqual(m.noCentro, 'linha', `no centro da notificação está "${m.noCentro}"`);

        await page.mouse.click(m.centro.x, m.centro.y);
        const visitas = await page.evaluate(() => window.__VISITS__ || []);
        assert.strictEqual(visitas.length, 1, `o clique na notificação devia navegar (visitas: ${JSON.stringify(visitas)})`);
        assert.strictEqual(visitas[0].url, '/__route__/reminders.at-risk');

        await page.close();
    });
}

// Revisão do #467 — o mesmo tamanho para «Rejeitar» e «Aceitar» até à ponta
// estreita (320 px), onde os dois rótulos partem em duas linhas.
for (const [largura, altura] of [[320, 568], [360, 740]]) {
    await test(`${largura}×${altura}: «Rejeitar» e «Aceitar» na mesma linha e com o mesmo tamanho`, async () => {
        const page = await abrir(largura, altura);
        const b = await page.evaluate((AVISO) => {
            const botoes = [...document.querySelector(AVISO).querySelectorAll('button')];
            const r = (texto) => botoes.find((x) => x.textContent.trim() === texto).getBoundingClientRect();
            return { rejeitar: r('Rejeitar não essenciais'), aceitar: r('Aceitar todos') };
        }, AVISO);
        // Âncora: os dois botões estão desenhados.
        assert.ok(b.rejeitar.width > 50 && b.aceitar.width > 50, 'os dois botões estão à vista');
        assert.strictEqual(Math.round(b.rejeitar.top), Math.round(b.aceitar.top), '«Rejeitar» e «Aceitar» na mesma linha');
        assert.strictEqual(b.rejeitar.height, b.aceitar.height, 'mesma altura');
        assert.strictEqual(b.rejeitar.width, b.aceitar.width, 'mesma largura');
        await page.close();
    });
}

// LF-100369 F1 — o carrossel de novidades (e com ele os 300 px de altura
// mínima do herói) ficou só na página inicial. Nas notificações o herói tem a
// altura do que lá está, com ou sem aviso: a regra dos 180 px só encolhe o
// herói alto da página inicial, nunca faz crescer este.
await test('390×844: feita a escolha, a marca sai e o herói não muda de altura', async () => {
    const page = await abrir(390, 844);
    const antes = await page.evaluate(() => document.querySelector('header').getBoundingClientRect().height);
    assert.ok(antes < 180, `fora da página inicial o herói não tem os 300 px nem sobe aos 180 (${antes} px)`);
    await page.getByRole('button', { name: 'Aceitar todos' }).click();
    await page.waitForTimeout(300);
    const depois = await page.evaluate(() => ({
        heroi: document.querySelector('header').getBoundingClientRect().height,
        marca: document.documentElement.classList.contains('lf-cookie-notice-open'),
    }));
    assert.strictEqual(depois.marca, false, 'a marca do aviso saiu');
    assert.strictEqual(Math.round(depois.heroi), Math.round(antes), `o herói fica igual (${antes} → ${depois.heroi})`);
    await page.close();
});

await test('390×844: com «Personalizar» os botões voltam à coluna', async () => {
    const page = await abrir(390, 844);
    await page.getByRole('button', { name: 'Personalizar' }).click();
    await page.waitForTimeout(300);
    // Âncora: as categorias estão mesmo abertas.
    assert.ok(await page.getByText('Estritamente Necessários', { exact: true }).isVisible(), 'as categorias estão abertas');
    const tops = await page.evaluate((AVISO) => {
        const botoes = [...document.querySelector(AVISO).querySelectorAll('button')];
        const t = (texto) => Math.round(botoes.find((x) => x.textContent.trim() === texto).getBoundingClientRect().top);
        return { rejeitar: t('Rejeitar não essenciais'), aceitar: t('Aceitar todos') };
    }, AVISO);
    assert.ok(tops.aceitar > tops.rejeitar, 'com as categorias abertas «Aceitar» fica por baixo de «Rejeitar»');
    await page.close();
});

await browser.close();
servidor.close();

console.log(`\n${passed} testes passaram.`);
