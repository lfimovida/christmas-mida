// LF-100296 — o aviso de cookies não pode tapar a acção da página.
//
// Porque é que este teste é de browser e não do renderizador estático dos
// outros testes JS: o defeito é de LAYOUT. O HTML já estava certo — o aviso é
// `position: fixed`, ocupa zero espaço no fluxo, e assenta por cima do fundo
// da página. Só um motor de layout real sabe onde o botão calhou e quem
// responde ao `elementFromPoint` no centro dele, que é exactamente a medição
// que apanhou o defeito. Renderizar para string não veria nada.
//
// Mede-se o que o cartão mediu, às mesmas três alturas de janela, com o
// scroller real (`document.scrollingElement`) e com tempo de assentamento
// depois do scroll — a medição original enganou-se por ler as posições no
// mesmo tick do `scrollTo`.
//
// A janela ALTA é o pior caso, não o mais seguro: a 1200 px o documento tem
// exactamente a altura da janela, portanto não há scroll nenhum por onde
// fugir ao aviso. É por isso que 1200 está aqui.
//
// Correr: `node tests/js/avisoCookiesReservaEspaco.test.mjs`
// (precisa do Chromium do Playwright: `npx playwright install chromium`).
import assert from 'node:assert';
import { build } from 'esbuild';
import { execFileSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

// As três alturas de janela medidas no cartão LF-100296.
const VIEWPORTS = [700, 1000, 1200];

// Duas formas de página, porque o defeito mudava de cara com elas:
//   - "curta": o conteúdo cabe na janela, o `min-h-screen` é que manda e o
//     documento fica com a altura exacta da janela — ZERO scroll. É o caso do
//     cartão a 1200 px, e o pior de todos: não há por onde fugir ao aviso.
//   - "comprida": o conteúdo passa a janela (documento ~1100, o mesmo do
//     cartão), como a página do comprador a 700 e a 1000 px.
const FORMAS = [
    { nome: 'curta', alturaConteudo: 260 },
    { nome: 'comprida', alturaConteudo: 1020 },
];

let chromium;

try {
    ({ chromium } = await import('playwright'));
} catch {
    // Vermelho e não «saltado» de propósito, na disciplina do corredor
    // (tests/js/run.mjs): um teste que não corre é indistinguível de um teste
    // que passa. O playwright já é uma devDependency do projeto.
    console.error('ERRO: o pacote playwright não está instalado — `npm ci`. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'cookie-notice-'));

// 1. O CSS do projeto, compilado pelo Tailwind com a configuração REAL. É
//    aqui que entram as regras da correcção (resources/css/app.css) e as
//    classes do aviso; nada é escrito à mão para o teste.
const cssOut = join(dir, 'app.css');
execFileSync(
    join(root, 'node_modules', '.bin', 'tailwindcss'),
    ['-c', join(root, 'tailwind.config.js'), '-i', join(root, 'resources/css/app.css'), '-o', cssOut, '--minify'],
    { cwd: root, stdio: 'pipe' },
);

// 2. A página do fixture + o aviso real, num «bundle» para o browser.
const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import Page from '${join(root, 'tests/js/fixtures/cookieNoticePage.jsx')}';
     window.route = (name) => '/__route__/' + name;
     createRoot(document.getElementById('app')).render(
         <Page contentHeight={Number(new URLSearchParams(location.search).get('h'))} />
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
    loader: { '.jsx': 'jsx', '.js': 'jsx' },
});

const html = `<!doctype html><html><head><meta charset="utf-8">
<style>${readFileSync(cssOut, 'utf8')}</style>
<style>body { margin: 0 }</style>
</head><body><div id="app"></div><script>${readFileSync(bundle, 'utf8')}</script></body></html>`;

// O Chromium que o Playwright traz pode não estar descarregado nesta
// máquina; o Chrome do sistema serve igualmente bem para medir layout.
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

// Servido por HTTP e não por `setContent`: em `about:blank` o Chrome recusa
// `document.cookie`, e é o cookie de consentimento que decide se o aviso
// aparece — sem origem verdadeira o teste mediria uma página sem aviso.
const servidor = createServer((_req, res) => {
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
    res.end(html);
});

await new Promise((ok) => servidor.listen(0, '127.0.0.1', ok));
const urlBase = `http://127.0.0.1:${servidor.address().port}/`;

const browser = await abrirBrowser();

if (!browser) {
    // Idem: não há como medir layout sem browser, e calar isso deixava o
    // defeito voltar sem ninguém dar por nada.
    console.error(
        'ERRO: não há Chromium nem Chrome para correr o teste de layout ' +
            '(`npx playwright install chromium`). ESTE TESTE NÃO CORREU.',
    );
    servidor.close();
    process.exit(1);
}

/** Mede o botão e o aviso depois de a página assentar, opcionalmente no fundo. */
async function medir(viewportHeight, alturaConteudo, { scrollToBottom, largura = 1280 }) {
    // Página nova a cada altura: sem cookie de consentimento, como um
    // visitante de primeira vez, e sem estado arrastado da medição anterior.
    const page = await browser.newPage({ viewport: { width: largura, height: viewportHeight } });
    await page.goto(`${urlBase}?h=${alturaConteudo}`, { waitUntil: 'load' });
    await page.waitForSelector('[role="dialog"][aria-labelledby="cookie-consent-title"]');

    if (scrollToBottom) {
        await page.evaluate(() => {
            const scroller = document.scrollingElement;
            scroller.scrollTop = scroller.scrollHeight;
        });
        // Assentar: ler no mesmo tick do scroll devolve posições velhas.
        await page.waitForTimeout(150);
    }

    const medida = await page.evaluate(() => {
        const botao = document.getElementById('accao-principal');
        const aviso = document.querySelector('[role="dialog"][aria-labelledby="cookie-consent-title"]');
        const b = botao.getBoundingClientRect();
        const a = aviso.getBoundingClientRect();
        const noCentro = document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2);

        return {
            botaoTopo: Math.round(b.top),
            botaoFundo: Math.round(b.bottom),
            avisoTopo: Math.round(a.top),
            avisoAltura: Math.round(a.height),
            avisoAlturaExacta: a.height,
            alturaDocumento: document.scrollingElement.scrollHeight,
            scrollMaximo: document.scrollingElement.scrollHeight - window.innerHeight,
            scrollAtual: document.scrollingElement.scrollTop,
            alcancavel: noCentro === botao || botao.contains(noCentro),
            quemEstaPorCima: noCentro ? noCentro.id || noCentro.tagName.toLowerCase() : null,
            paddingDoBody: getComputedStyle(document.body).paddingBottom,
            marcaNoHtml: document.documentElement.classList.contains('lf-cookie-notice-open'),
        };
    });

    return { page, medida };
}

/**
 * A faixa reservada tem de valer a altura REAL do aviso. Compara-se com
 * tolerância de 1 px de propósito: a altura verdadeira é fraccionária e o
 * componente arredonda para CIMA (`Math.ceil`), porque reservar de menos volta
 * a tapar e reservar 1 px a mais não se vê.
 */
function faixaCobreOAviso(medida) {
    const faixa = Number.parseFloat(medida.paddingDoBody);

    return (
        Number.isFinite(faixa) &&
        faixa >= medida.avisoAlturaExacta - 0.01 &&
        faixa <= medida.avisoAlturaExacta + 1
    );
}

let passed = 0;
function test(name, fn) {
    return Promise.resolve(fn()).then(() => {
        passed++;
        console.log('  ok -', name);
    });
}

for (const forma of FORMAS) {
    for (const altura of VIEWPORTS) {
        for (const scrollToBottom of [false, true]) {
            const estado = scrollToBottom ? 'com scroll até ao fim' : 'em repouso';

            await test(`página ${forma.nome}, janela de ${altura} px, ${estado}`, async () => {
                const { page, medida } = await medir(altura, forma.alturaConteudo, { scrollToBottom });

                console.log(
                    `     doc ${medida.alturaDocumento} / scrollMax ${medida.scrollMaximo} / ` +
                        `scroll ${medida.scrollAtual} / botão ${medida.botaoTopo}–${medida.botaoFundo} / ` +
                        `aviso ${medida.avisoTopo} (altura ${medida.avisoAltura})`,
                );

                const livre =
                    medida.alcancavel &&
                    medida.botaoFundo <= medida.avisoTopo &&
                    medida.botaoTopo >= 0;

                if (forma.nome === 'curta') {
                    // A página curta exige DUAS coisas, e só as duas juntas
                    // dizem o que a correcção promete.
                    //
                    // Porque não chega «livre OU ainda há scroll para fazer»:
                    // essa alternativa aceita como saída um scroll que a
                    // própria reserva acabou de inventar. Apagando só a regra
                    // do `min-h-screen` e ficando com o `padding-bottom`, a
                    // página cresce 203 px, o botão continua tapado EM
                    // REPOUSO (1136–1184 debaixo do aviso a 997) e o teste
                    // passava à mesma, porque os 203 px de scroll novo
                    // contavam como escapatória. Medido.
                    //
                    // Numa página que cabia na janela não há scroll nenhum a
                    // fazer: ou o botão nasce acima do aviso, ou o visitante
                    // não tem como lá chegar.
                    assert.ok(
                        livre,
                        `botão ${medida.botaoTopo}–${medida.botaoFundo}, aviso ${medida.avisoTopo}, ` +
                            `centro devolve "${medida.quemEstaPorCima}" — numa página curta não há ` +
                            'scroll nenhum para compensar',
                    );

                    // E a reserva não pode fazer aparecer scroll onde não
                    // havia: o encolhimento do `min-h-screen` devolve à altura
                    // da janela exactamente o que o `padding-bottom` lhe
                    // acrescenta. 1 px de tolerância porque a altura do aviso é
                    // fraccionária e a reserva arredonda para cima.
                    assert.ok(
                        medida.scrollMaximo <= 1,
                        `a reserva inventou ${medida.scrollMaximo} px de scroll numa página que ` +
                            `cabia na janela (documento ${medida.alturaDocumento} para ${altura} px ` +
                            'de janela): o botão passa a depender de o visitante descer',
                    );
                    assert.ok(
                        medida.alturaDocumento <= altura + 1,
                        `o documento ficou com ${medida.alturaDocumento} px numa janela de ${altura}`,
                    );
                } else if (scrollToBottom) {
                    // Página comprida: descer É a saída legítima, mas no fim
                    // do scroll já não há desculpa nenhuma.
                    assert.ok(
                        livre,
                        `botão ${medida.botaoTopo}–${medida.botaoFundo}, aviso ${medida.avisoTopo}, ` +
                            `centro devolve "${medida.quemEstaPorCima}" — e não há mais scroll para fazer`,
                    );
                } else {
                    assert.ok(
                        livre || medida.scrollAtual < medida.scrollMaximo,
                        'o botão está tapado e a página já não desce mais',
                    );
                }

                assert.ok(
                    faixaCobreOAviso(medida),
                    `a faixa reservada (${medida.paddingDoBody}) tem de ser a altura REAL do ` +
                        `aviso (${medida.avisoAlturaExacta}), não um valor fixo`,
                );
                assert.ok(medida.marcaNoHtml, 'o <html> está marcado enquanto o aviso está à vista');

                await page.close();
            });
        }
    }
}

await test('a faixa reservada desaparece assim que o aviso é dispensado', async () => {
    const { page } = await medir(1000, 260, { scrollToBottom: false });

    await page.getByRole('button', { name: 'Rejeitar não essenciais' }).click();
    await page.waitForSelector('[role="dialog"][aria-labelledby="cookie-consent-title"]', { state: 'detached' });

    const depois = await page.evaluate(() => ({
        paddingDoBody: getComputedStyle(document.body).paddingBottom,
        marcaNoHtml: document.documentElement.classList.contains('lf-cookie-notice-open'),
        variavel: document.documentElement.style.getPropertyValue('--lf-cookie-notice-height'),
    }));

    assert.strictEqual(depois.paddingDoBody, '0px', 'não pode ficar uma faixa morta no fundo de todas as páginas');
    assert.strictEqual(depois.marcaNoHtml, false, 'a marca sai do <html>');
    assert.strictEqual(depois.variavel, '', 'e a variável de altura também');

    await page.close();
});

await test('a faixa acompanha a altura real quando o aviso cresce («Personalizar»)', async () => {
    const { page, medida } = await medir(1000, 260, { scrollToBottom: false });

    await page.getByRole('button', { name: 'Personalizar' }).click();
    await page.waitForTimeout(150);

    const depois = await page.evaluate(() => {
        const aviso = document.querySelector('[role="dialog"][aria-labelledby="cookie-consent-title"]');

        return {
            avisoAltura: Math.round(aviso.getBoundingClientRect().height),
            avisoAlturaExacta: aviso.getBoundingClientRect().height,
            paddingDoBody: getComputedStyle(document.body).paddingBottom,
        };
    });

    assert.ok(depois.avisoAltura > medida.avisoAltura, 'o aviso cresce mesmo ao abrir as categorias');
    assert.ok(
        faixaCobreOAviso(depois),
        `a faixa (${depois.paddingDoBody}) tem de crescer com ele (${depois.avisoAlturaExacta}) — ` +
            'é por isto que a altura é medida e não escrita à mão',
    );

    await page.close();
});

await test('num ecrã estreito a faixa é a altura DESSE ecrã, não a do ecrã largo', async () => {
    // O texto do aviso quebra em mais linhas quando o ecrã estreita, por isso
    // a altura não é uma constante — uma faixa de 200 px escritos à mão fica
    // errada logo na primeira quebra. Aqui compara-se o mesmo aviso em dois
    // ecrãs e exige-se que a faixa siga cada um.
    const largo = await medir(844, 260, { scrollToBottom: false, largura: 1280 });
    const estreito = await medir(844, 260, { scrollToBottom: false, largura: 390 });

    console.log(
        `     largo: aviso ${largo.medida.avisoAltura} px / faixa ${largo.medida.paddingDoBody}; ` +
            `estreito: aviso ${estreito.medida.avisoAltura} px / faixa ${estreito.medida.paddingDoBody}`,
    );

    assert.notStrictEqual(
        estreito.medida.avisoAltura,
        largo.medida.avisoAltura,
        'os dois ecrãs têm de dar alturas diferentes, senão este teste não prova nada',
    );
    assert.ok(faixaCobreOAviso(estreito.medida), 'a faixa segue o ecrã estreito');
    assert.ok(faixaCobreOAviso(largo.medida), 'a faixa segue o ecrã largo');

    await largo.page.close();
    await estreito.page.close();
});

await browser.close();
servidor.close();

console.log(`\n${passed} testes passaram.`);
