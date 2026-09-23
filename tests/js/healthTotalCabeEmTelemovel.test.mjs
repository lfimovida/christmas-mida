// LF-100318 — no simulador público de saúde, o cartão TOTAL tem de caber num
// telemóvel de 375 px.
//
// O DEFEITO: nas linhas obrigatórias o valor à direita estava marcado
// `whitespace-nowrap flex-shrink-0` — nem quebra, nem encolhe. No Total, a
// linha «Ambulatório Consultas» tem como valor «8 consultas, 2 exames e 2
// análises por ano», que a 375 px mede mais do que a linha inteira. O nome,
// que é `flex-1 min-w-0`, era o único que podia ceder, e cedeu tudo: 0 px de
// largura, as letras empilhadas na vertical, e a página com scroll horizontal
// (medido em dev a 23/09/2026: 407 px de documento para 360 px visíveis).
//
// Só um motor de layout real diz quanto mede um nome depois do flexbox
// distribuir o espaço, por isso é um teste de browser, com o mesmo arnês do
// avisoCookiesReservaEspaco.test.mjs: o CSS do projeto compilado pelo Tailwind
// com a configuração REAL, o componente REAL num bundle, e o Chromium do
// Playwright (nunca o Chrome partilhado).
//
// O QUE SE AFIRMA, a cada largura (375 e 390 de telemóvel; 768 e 1024, onde
// os cartões estavam em três colunas estreitas e passaram a empilhar-se;
// 1280 e 1366, onde o cartão é uma de três colunas):
//   A. ÂNCORA POSITIVA — a linha «Ambulatório Consultas» existe no cartão
//      TOTAL e tem o valor longo. Sem isto, «o nome não está esmagado» passava
//      num ecrã que nem a desenhasse.
//   B. o nome tem largura e NUNCA parte uma palavra a meio: é pelo menos tão
//      largo como a sua palavra mais comprida («Ambulatório»). É o invariante
//      que distingue «quebra em duas linhas» (aceitável) de «letras
//      empilhadas» (o defeito); uma contagem de linhas fixa não o distingue.
//   C. a página não tem scroll horizontal (scrollWidth <= innerWidth).
//   D. o valor continua inteiro à direita do nome, alinhado à direita.
//   E. CONTROLO — um valor CURTO («50.000 €», ao lado do nome mais comprido
//      do cartão) continua numa linha só e dentro da linha, a TODAS as
//      larguras: a correcção não pode partir os valores que sempre couberam.
//      E o mesmo para TODAS as quantias em euros dos três cartões (a
//      «Hospitalização» do Simples, do Completo e do Total parte-se antes da
//      do Total com o nome comprido).
//      Era isto que falhava com três colunas a partir de `md`: a 768 px
//      (~160 px úteis por linha) «50.000 €» partia-se letra a letra, a
//      1024 px em duas linhas.
//
// Correr: `node tests/js/healthTotalCabeEmTelemovel.test.mjs`
import { build } from 'esbuild';
import { execFileSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');

const LARGURAS = [375, 390, 768, 1024, 1280, 1366];
const NOME_LONGO = 'Ambulatório Consultas';
const VALOR_LONGO = '8 consultas, 2 exames e 2 análises por ano';

let chromium;
try {
    ({ chromium } = await import('playwright'));
} catch {
    console.error('ERRO: o pacote playwright não está instalado — `npm ci`. ESTE TESTE NÃO CORREU.');
    process.exit(1);
}

const cache = join(root, 'node_modules', '.cache', 'lf-js-tests');
mkdirSync(cache, { recursive: true });
const dir = mkdtempSync(join(cache, 'health-total-mobile-'));

// 1. O CSS do projeto, pelo Tailwind com a configuração real: é o `content`
//    dela que decide se as classes do componente existem no CSS.
const cssOut = join(dir, 'app.css');
execFileSync(
    join(root, 'node_modules', '.bin', 'tailwindcss'),
    ['-c', join(root, 'tailwind.config.js'), '-i', join(root, 'resources/css/app.css'), '-o', cssOut, '--minify'],
    { cwd: root, stdio: 'pipe' },
);

// 2. A resposta da API com os três planos (LF-100173 §2.1, prémios anuais de
//    um tomador de 31 anos). No Total, o 46 (Consultas) é uma das incluídas e
//    desenha-se entre as obrigatórias — é essa a linha do defeito.
const cob = (codigo, descricao, capital, premioTotal) => ({ codigo, descricao, capital, premioTotal });
const DEZ_OPCIONAIS = [
    cob(4, 'MORTE POR ACIDENTE', 0, 29.11),
    cob(23, 'INTERNACIONAL', 0, 24.25),
    cob(42, 'AMBULATORIO', 1000, 291.21),
    cob(42, 'AMBULATORIO', 2000, 469.56),
    cob(46, 'CONSULTAS', 0, 157.66),
    cob(36, 'CMP SAUDE 2', 0, 46.57),
    cob(17, 'CMP SAUDE 1', 0, 14.55),
    cob(43, 'ESTOMATOLOGIA', 250, 145.53),
    cob(43, 'ESTOMATOLOGIA', 500, 218.29),
    cob(45, 'DENTINET', 0, 58.21),
];
const OBRIGATORIAS = {
    40: [cob(0, 'COBERTURA PRINCIPAL', 0, 145.05), cob(19, 'CMP SAUDE 3', 0, 6.06)],
    41: [cob(0, 'COBERTURA PRINCIPAL', 0, 332.35), cob(19, 'CMP SAUDE 3', 0, 6.06), cob(22, 'PARTO', 0, 65.49)],
    42: [cob(0, 'COBERTURA PRINCIPAL', 0, 332.35), cob(19, 'CMP SAUDE 3', 0, 6.06), cob(22, 'PARTO', 0, 65.49)],
};
const data = {
    numberOfPeople: 1,
    opcoesPlano: [40, 41, 42].map((tipo) => ({
        tipo,
        premioTotal: tipo === 40 ? 151.11 : tipo === 41 ? 403.9 : 1205.34,
        coberturasObrigatorias: OBRIGATORIAS[tipo],
        coberturasOpcionais: DEZ_OPCIONAIS,
    })),
};

const entry = join(dir, 'entry.jsx');
writeFileSync(
    entry,
    `import { createRoot } from 'react-dom/client';
     import SimulatorHealthResult from '${join(root, 'resources/js/Components/Simulator/SimulatorHealthResult.jsx')}';
     window.route = (name) => '/__route__/' + name;
     createRoot(document.getElementById('app')).render(
         <SimulatorHealthResult data={${JSON.stringify(data)}} simulationToken="t" isPublic={true} onNewSimulation={() => {}} />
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
    loader: { '.jsx': 'jsx', '.js': 'jsx', '.png': 'dataurl', '.svg': 'dataurl', '.jpg': 'dataurl' },
});

const html = `<!doctype html><html><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>${readFileSync(cssOut, 'utf8')}</style>
<style>body { margin: 0 }</style>
</head><body><div id="app"></div><script>${readFileSync(bundle, 'utf8')}</script></body></html>`;

const servidor = createServer((req, res) => {
    if (req.url === '/') {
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
    console.error(
        'ERRO: não há Chromium nem Chrome para correr o teste de layout ' +
            '(`npx playwright install chromium`). ESTE TESTE NÃO CORREU.',
    );
    servidor.close();
    process.exit(1);
}

let failures = 0;
let passed = 0;
function assert(cond, msg) {
    if (!cond) {
        console.error('  FAIL:', msg);
        failures++;
    } else {
        passed++;
        console.log('  ok:', msg);
    }
}

/** Mede, no cartão TOTAL, a linha cujo nome é `nome`. */
async function medirLinha(page, nome) {
    return page.evaluate(({ nome }) => {
        // O cartão TOTAL: o bloco cujo título (<b>) diz «TOTAL». A lista de
        // obrigatórias é o bloco branco a seguir ao cabeçalho do cartão.
        const titulo = [...document.querySelectorAll('p > b')].find((b) => b.textContent.trim() === 'TOTAL');
        if (!titulo) return { erro: 'não encontrei o cartão TOTAL' };
        const cartao = titulo.closest('.p-2');
        const spans = [...cartao.querySelectorAll('span')];
        const nomeEl = spans.find((s) => s.textContent.trim() === nome);
        if (!nomeEl) return { erro: `não encontrei «${nome}» no cartão TOTAL` };
        const linha = nomeEl.parentElement;
        const valorEl = nomeEl.nextElementSibling;
        const n = nomeEl.getBoundingClientRect();
        const v = valorEl.getBoundingClientRect();
        const l = linha.getBoundingClientRect();
        const alturaLinhaTexto = parseFloat(getComputedStyle(nomeEl).lineHeight) || 24;
        // A palavra mais comprida do nome, medida com a MESMA fonte, sem quebra.
        const sonda = document.createElement('span');
        sonda.style.whiteSpace = 'nowrap';
        sonda.style.position = 'absolute';
        sonda.style.visibility = 'hidden';
        nomeEl.appendChild(sonda);
        let palavraMaisLarga = 0;
        for (const palavra of nome.split(/\s+/)) {
            sonda.textContent = palavra;
            palavraMaisLarga = Math.max(palavraMaisLarga, sonda.getBoundingClientRect().width);
        }
        sonda.remove();
        const alturaLinhaValor = parseFloat(getComputedStyle(valorEl).lineHeight) || 24;
        return {
            valor: valorEl.textContent.trim(),
            nomeLargura: n.width,
            palavraMaisLarga,
            nomeLinhas: Math.round(n.height / alturaLinhaTexto),
            valorLinhas: Math.round(v.height / alturaLinhaValor),
            valorAlinhamento: getComputedStyle(valorEl).textAlign,
            valorADireitaDoNome: v.left >= n.right - 0.5,
            valorDentroDaLinha: v.right <= l.right + 0.5 && v.left >= l.left - 0.5,
            scrollWidth: document.documentElement.scrollWidth,
            innerWidth: window.innerWidth,
        };
    }, { nome });
}

for (const largura of LARGURAS) {
    console.log(`\n-- ${largura} px --`);
    const page = await browser.newPage({ viewport: { width: largura, height: 900 } });
    await page.goto(urlBase, { waitUntil: 'load' });
    await page.waitForSelector('p > b');

    const m = await medirLinha(page, NOME_LONGO);
    if (m.erro) {
        assert(false, `${largura} px: ${m.erro}`);
        await page.close();
        continue;
    }
    console.log(
        `     nome ${m.nomeLargura.toFixed(1)} px × ${m.nomeLinhas} linha(s) / valor ${m.valorLinhas} linha(s) / ` +
            `documento ${m.scrollWidth} para ${m.innerWidth} visíveis`,
    );

    // A. âncora positiva
    assert(m.valor === VALOR_LONGO, `${largura} px: a linha «${NOME_LONGO}» existe no Total com o valor longo (vi «${m.valor}»)`);
    // B. o nome tem largura e não está empilhado
    assert(m.palavraMaisLarga > 40, `${largura} px: premissa — a palavra mais comprida do nome mede ${m.palavraMaisLarga.toFixed(1)} px`);
    assert(m.nomeLargura >= m.palavraMaisLarga - 0.5,
        `${largura} px: o nome não parte palavras (${m.nomeLargura.toFixed(1)} px >= ${m.palavraMaisLarga.toFixed(1)} px da palavra mais comprida)`);
    // C. sem scroll horizontal
    assert(m.scrollWidth <= m.innerWidth, `${largura} px: sem scroll horizontal (${m.scrollWidth} <= ${m.innerWidth})`);
    // D. o valor fica à direita, dentro da linha, alinhado à direita
    assert(m.valorADireitaDoNome && m.valorDentroDaLinha, `${largura} px: o valor fica à direita do nome e dentro da linha`);
    assert(m.valorAlinhamento === 'right' || m.valorLinhas === 1,
        `${largura} px: se o valor quebra, alinha à direita (vi ${m.valorAlinhamento}, ${m.valorLinhas} linha(s))`);

    // E. controlo: os valores curtos continuam numa linha só
    {
        const nome = 'Reforço de capital de Hospitalização por Doenças Graves';
        const valor = '50.000 €';
        const c = await medirLinha(page, nome);
        if (c.erro) {
            assert(false, `${largura} px: ${c.erro}`);
            await page.close();
            continue;
        }
        assert(c.valor === valor, `${largura} px: controlo «${nome}» tem o valor ${valor} (vi «${c.valor}»)`);
        assert(c.valorDentroDaLinha && c.scrollWidth <= c.innerWidth, `${largura} px: controlo — «${c.valor}» fica dentro da linha`);
        assert(c.valorLinhas === 1, `${largura} px: controlo — o valor curto «${c.valor}» continua numa linha só`);
    }
    {
        const quantias = await page.evaluate(() => {
            const out = [];
            for (const b of document.querySelectorAll('p > b')) {
                const cartao = b.closest('.p-2');
                if (!cartao) continue;
                for (const linha of cartao.querySelectorAll('.bg-white.p-6 > div.flex')) {
                    const [nomeEl, valorEl] = linha.children;
                    const valor = valorEl.textContent.trim();
                    if (!/€$/.test(valor)) continue;
                    const v = valorEl.getBoundingClientRect();
                    const l = linha.getBoundingClientRect();
                    const alt = parseFloat(getComputedStyle(valorEl).lineHeight) || 24;
                    out.push({
                        onde: `${b.textContent.trim()} / ${nomeEl.textContent.trim()} = ${valor}`,
                        linhas: Math.round(v.height / alt),
                        dentro: v.right <= l.right + 0.5,
                    });
                }
            }
            return out;
        });
        // Âncora: os três cartões têm quantias (a «Hospitalização» de cada um).
        assert(quantias.length >= 3, `${largura} px: premissa — há quantias em euros nos cartões (vi ${quantias.length})`);
        const partidas = quantias.filter((q) => q.linhas !== 1 || !q.dentro).map((q) => q.onde);
        assert(partidas.length === 0,
            `${largura} px: nenhuma quantia em euros parte nem sai da linha, nos três cartões (partidas: ${partidas.join('; ') || 'nenhuma'})`);
    }
    await page.close();
}

await browser.close();
servidor.close();

if (failures > 0) {
    console.error(`\n${failures} asserção(ões) falharam, ${passed} passaram.`);
    process.exit(1);
}
console.log(`\n${passed} asserções passaram.`);
