#!/usr/bin/env node
// LF-100279 — corredor dos testes de JS: DESCOBRE os ficheiros na pasta em vez
// de os enumerar à mão.
//
// PORQUE EXISTE: o `npm run test:js` era uma cadeia de `&&` com os nomes dos
// ficheiros escritos um a um. Um ficheiro fora dessa lista nunca corria — e um
// ficheiro que ninguém corre é indistinguível de um ficheiro que passa: a pasta
// mostrava 31 testes, a cadeia corria 12, e o comando dizia VERDE sobre os
// outros 19. Foi assim que o `bankChoiceMissingValues` e o `simulationMap`
// ficaram escondidos (LF-1423) e o `realEstateProcess` antes deles. A mesma
// doença do [[LF-100277]] pelo outro lado: ali o vermelho deixou de ser lido,
// aqui nem chegava a existir.
//
// DOIS MODELOS DE EXECUÇÃO convivem nesta pasta e o corredor tem de dar com os
// dois:
//   • ficheiros que importam `node:test` — imprimem TAP e têm casos contáveis;
//   • scripts de asserções — correm de cima a baixo e imprimem as suas próprias
//     linhas `ok`, abortando na primeira asserção falhada.
// Correr só um dos modelos deixaria o outro por correr e continuaria verde, que
// é exatamente o defeito que se está a corrigir. Por isso o resumo final conta
// FICHEIROS, casos `node:test` e linhas `ok` dos scripts: um corredor que
// silenciosamente corra menos ficheiros também é verde.
//
// DUAS CORREÇÕES da revisão adversarial do #352 (o resumo sozinho não chegava):
//   • a descoberta é RECURSIVA — sem isso, `mkdir arquivo && mv` tirava
//     ficheiros da rede e o corredor dizia «toda a pasta correu e passou»;
//   • há um PISO POR FICHEIRO — um ficheiro que sai a 0 sem executar nada
//     contável deixou de contar como verde, porque é indistinguível de um
//     ficheiro que passa (a doença inteira do LF-100279, em ponto pequeno).
//
// Correr: `npm run test:js` (ou `node tests/js/run.mjs`).

import { spawn } from 'node:child_process';
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { BUNDLE_CACHE, runBundleDir } from './bundleDir.mjs';

const here = dirname(fileURLToPath(import.meta.url));

// Ficheiros `.mjs` desta pasta que NÃO são testes. Tem de ser uma lista
// explícita: qualquer outro ficheiro que não termine em `.test.mjs` faz o
// comando falhar, em vez de ficar calado fora da rede (é o nº 32 do LF-100279).
// NÃO usar isto como lista de exclusão de testes — um teste que chateia
// corrige-se ou abre card, nunca se muda de nome para aqui.
// Caminhos RELATIVOS a tests/js/ (com `/`), não nomes: a descoberta desce a
// subpastas, por isso um auxiliar dentro de uma subpasta tem de ser declarado
// com a subpasta.
const HELPERS = new Set([
    'run.mjs',        // este corredor
    'renderPage.mjs', // harness de render SSR partilhado pelos testes de página
    // LF-100431 — a pasta temporária de cada bundle esbuild, apagada à saída
    // do processo do teste.
    'bundleDir.mjs',
    // LF-100276 — renderizador React mínimo (sobre o react-reconciler), para os
    // testes que precisam de ver o que acontece ENTRE dois renders: o
    // `renderPage.mjs` dá HTML estático e não consegue responder a «os props
    // mudaram E o componente NÃO foi remontado?».
    'reactHarness.mjs',
    // LF-100296 — a página de fixture do teste de layout do aviso de cookies
    // (a forma «contentor `min-h-screen` com a acção no fundo»). É material do
    // teste, não um teste: quem a corre é o avisoCookiesReservaEspaco.
    'fixtures/cookieNoticePage.jsx',
    // LF-100571 — a página de fixture do whatsappNotificationAnchor (a
    // notificação de WhatsApp abre a âncora da conversa). Material do teste.
    'fixtures/whatsappNotificationPage.jsx',
    // LF-100361 — stubs que o homepageRoleCards troca pelo layout e pelo botão
    // de responsabilidade (opção replaceModules do renderPage). Material do
    // teste, não testes.
    'stubs/HomepageLayoutStub.jsx',
    'stubs/PassThroughLayoutStub.jsx',
    'stubs/ResponsibilityButtonStub.jsx',
    // LF-1701 — o layout que o contratosRede2 põe no lugar do da app (opção
    // replaceModules do renderPage). Material do teste, não testes.
    'stubs/PassThroughLayoutStub.jsx',
    // LF-100298 — idem para os elementos fixos ao fundo (Mida, toasts); quem
    // a corre é o avisoCookiesFixosAoFundo.
    'fixtures/cookieNoticeFixedPage.jsx',
    // LF-100411 — os casos da regra «esta FINE ainda é desta coluna?», corridos
    // pelo fineOrphanBelongsToColumn e pelo FineBelongsToColumnParityTest (PHP).
    'fixtures/fineBelongsToColumn.json',
    // LF-100369 (merge com o main de 19/10) — as violações da paleta em código
    // do main posterior a 07/10, que o designTokensGuard desconta.
    'fixtures/designTokensGuard.main-baseline.json',
    'fixtures/simulatorRatesNotificationPage.jsx',
    // LF-100327 — a página real das notificações com o aviso por cima, e o
    // stub do Inertia para páginas montadas no browser; quem as corre é o
    // sininhoAvisoCookies.
    'fixtures/notificationsPage.jsx',
    'fixtures/inertiaBrowserStub.jsx',
    // The insurance RGPD keyboard browser test (insuranceRgpdFailedKeyboard.test.mjs, ed4c15fb41)
    // renders these pages and stubs: test material, not tests.
    'fixtures/axiosReject422Stub.js',
    'fixtures/inertiaReloadStub.jsx',
    'fixtures/insuranceRgpdCardResendPage.jsx',
    'fixtures/insuranceRgpdFailedNotificationPage.jsx',
    // LF-100387 — a página das notificações do imobiliário (o sininho que abre
    // o processo); quem a corre é o realEstateNotificationsClick.
    'fixtures/realEstateNotificationsPage.jsx',
    // LF-100369 B4 — um modal migrado real, montado no browser; quem a corre é
    // o modalA11y.
    'fixtures/modalA11yPage.jsx',
    // LF-1553 — o GuidedTourRunner real; quem a corre é o guidedTourEngine.
    'fixtures/guidedTourPage.jsx',
    // LF-1409 — a página do aviso das taxas do simulador, montada pelo
    // simulatorRatesNotificationClick; material do teste, não um teste.
    'fixtures/simulatorRatesNotificationPage.jsx',
    // LF-1560 — as páginas do portal do cliente montadas pelo portalAutoFetchRetry
    // e pelo portalDocumentsNotificationClick; material do teste, não testes.
    'fixtures/portalAutoFetchRetryPage.jsx',
    // LF-1629 — a mesma página, com um serviço de sessões a fingir (portalAutoFetchBackground)
    'fixtures/portalAutoFetchBackgroundPage.jsx',
    'fixtures/portalDocumentsNotificationPage.jsx',
    // LF-101105 — the shared confirmation opened from buttons; run by askDialogReturnFocus.
    'fixtures/askDialogFocusPage.jsx',
]);

const SUFFIX = '.test.mjs';
const TIMEOUT_MS = 5 * 60 * 1000;

// RECURSIVO de propósito (revisão do #352, A2). Com `readdirSync(here)` a
// varredura parava à porta da primeira subpasta: um `mkdir tests/js/arquivo`
// seguido de `mv` tirava ficheiros da rede sem acender nada — não contavam
// como testes (não estavam na pasta) nem como *strays* (o filtro `isFile()`
// ignorava-os). Medido: mover 10 dos 32, incluindo os dois vermelhos, dava
// «toda a pasta correu e passou» e saída 0. É o nº 32 do LF-100279 a nascer
// fora da rede outra vez, pela porta do lado.
//
// `parentPath` é o campo do Node ≥ 20.12 (aqui: 22.23.1); o `path` antigo fica
// como alternativa para não depender da versão exata do runtime.
const entries = readdirSync(here, { withFileTypes: true, recursive: true })
    .filter((e) => e.isFile())
    .map((e) => relative(here, join(e.parentPath ?? e.path, e.name)).split(sep).join('/'))
    .sort();

const testFiles = entries.filter((n) => n.endsWith(SUFFIX));
const strays = entries.filter((n) => !n.endsWith(SUFFIX) && !HELPERS.has(n));

if (strays.length > 0) {
    // Dito já aqui (e repetido no resumo) para não se esperar pela suite toda
    // só para descobrir que há um ficheiro fora da rede.
    console.error('\n✗ ficheiros em tests/js/ que NINGUÉM corre: ' + strays.join(', '));
}

if (testFiles.length === 0) {
    console.error(`\nERRO: nenhum ficheiro ${SUFFIX} encontrado em ${here}. O corredor não está a ver a pasta.`);
    process.exit(1);
}

/** `node:test` ou script de asserções? Decide-se pelo que o ficheiro importa. */
const isNodeTestFile = (name) =>
    /from\s+['"]node:test['"]/.test(readFileSync(join(here, name), 'utf8'));

// LF-100431 — cada corrida tem a SUA pasta de bundles dentro da cache, e
// apaga-a no fim. O bundleDir.mjs já apaga as pastas de cada ficheiro quando o
// processo dele termina, mas um ficheiro morto pelo SIGKILL do timeout não
// chega ao evento `exit`: sem isto, as pastas dele ficavam para sempre (foi
// assim, e pela falta de qualquer limpeza, que a cache chegou a 14 GB). Pasta
// POR CORRIDA e não «apagar o que for novo na cache»: o node_modules dos
// worktrees é um symlink para o do checkout principal, por isso várias
// corridas partilham a mesma cache ao mesmo tempo e uma não pode apagar os
// bundles da outra a meio.
// O bundleDir regista a pasta para a apagar no `exit` deste processo.
const runDir = runBundleDir();
// Ctrl-C / `timeout` / ssh que cai: sem isto o Node sai sem emitir `exit`. O
// ficheiro que estiver a correr morre primeiro, com o GRUPO de processos dele
// — há testes que lançam o tailwindcss para dentro da pasta da corrida, e um
// neto órfão recriava-a depois de apagada (revisões do #478).
let running = null;
/** Mata o ficheiro de teste e tudo o que ele lançou (o filho é líder de grupo). */
const killGroup = (child) => {
    try {
        process.kill(-child.pid, 'SIGKILL');
    } catch {
        // O grupo já acabou.
    }
};
for (const [signal, code] of [['SIGINT', 130], ['SIGTERM', 143], ['SIGHUP', 129]]) {
    process.once(signal, () => {
        if (running) killGroup(running);
        process.exit(code);
    });
}

const runFile = (name) =>
    new Promise((resolve) => {
        const child = spawn(process.execPath, [join(here, name)], {
            cwd: join(here, '..', '..'),
            // LF_JS_TESTS_RUNNER: o bundleDirCleanup.test.mjs usa-o para saber
            // que corre dentro do run.mjs e que a pasta da corrida TEM de vir.
            env: { ...process.env, LF_JS_TESTS_RUN_DIR: runDir, LF_JS_TESTS_RUNNER: '1' },
            stdio: ['ignore', 'pipe', 'pipe'],
            // Grupo de processos próprio, para o killGroup o poder matar inteiro.
            detached: true,
        });
        running = child;
        let out = '';
        const timer = setTimeout(() => {
            out += `\n[run.mjs] TIMEOUT ao fim de ${TIMEOUT_MS / 1000}s — ficheiro morto.\n`;
            killGroup(child);
        }, TIMEOUT_MS);
        // O output de cada ficheiro é reemitido tal e qual: as linhas que os
        // scripts imprimem têm de aparecer, senão não se consegue verificar
        // pela contagem que correram mesmo.
        child.stdout.on('data', (d) => { out += d; process.stdout.write(d); });
        child.stderr.on('data', (d) => { out += d; process.stderr.write(d); });
        child.on('close', (code) => {
            running = null;
            clearTimeout(timer);
            resolve({ code: code ?? 1, out });
        });
    });

/** Casos contados no TAP que o `node:test` imprime em fim de execução. */
const tapCount = (out, field) => {
    const m = out.match(new RegExp(`^# ${field} (\\d+)`, 'm'));
    return m ? Number(m[1]) : 0;
};
/** Linhas `ok` que os scripts de asserções imprimem (`  ok: …` ou `  ok - …`). */
const okLines = (out) => (out.match(/^\s*ok[\s:-]/gm) || []).length;

const results = [];
for (const name of testFiles) {
    const mode = isNodeTestFile(name) ? 'node:test' : 'script';
    console.log(`\n── ${name} [${mode}] ──`);
    const { code, out } = await runFile(name);
    results.push({
        name,
        mode,
        code,
        cases: mode === 'node:test' ? tapCount(out, 'tests') : okLines(out),
        failed: mode === 'node:test' ? tapCount(out, 'fail') : (code === 0 ? 0 : 1),
    });
}

const sum = (list, k) => list.reduce((a, r) => a + r[k], 0);
const nodeTest = results.filter((r) => r.mode === 'node:test');
const scripts = results.filter((r) => r.mode === 'script');
const broken = results.filter((r) => r.code !== 0);
// PISO POR FICHEIRO (revisão do #352, M1). Um ficheiro que sai a 0 sem executar
// uma única asserção era contado como corrido e verde: somava 0 e não aparecia
// em lado nenhum. O resumo MOSTRAVA as contagens mas nunca as AFIRMAVA — quem
// tinha de reparar na descida era um humano a comparar números entre execuções,
// que é exatamente a disciplina que falhou no LF-100277. Um ficheiro só conta
// como corrido se deixar prova de que correu.
const silent = results.filter((r) => r.code === 0 && r.cases === 0);

console.log('\n══ resumo (LF-100279) ══');
console.log(`ficheiros descobertos : ${testFiles.length}`);
console.log(`ficheiros corridos    : ${results.length}`);
console.log(`  node:test  : ${nodeTest.length} ficheiros, ${sum(nodeTest, 'cases')} casos`);
console.log(`  scripts    : ${scripts.length} ficheiros, ${sum(scripts, 'cases')} asserções impressas`);
console.log(`ficheiros vermelhos   : ${broken.length}`);
for (const r of broken) console.log(`  ✗ ${r.name} [${r.mode}] (saída ${r.code})`);
console.log(`ficheiros sem prova   : ${silent.length}`);

if (silent.length > 0) {
    console.error('\n✗ ficheiros que saíram a 0 sem executar nada de contável:');
    for (const r of silent) console.error(`    ${r.name} [${r.mode}] — 0 ${r.mode === 'node:test' ? 'casos' : 'linhas ok'}`);
    console.error(
        '  Um ficheiro assim é indistinguível de um ficheiro que passa. Um teste `node:test`\n'
        + '  tem de declarar pelo menos um `test(...)`; um script de asserções tem de imprimir\n'
        + '  pelo menos uma linha `  ok - …` (é como o corredor o vê correr).'
    );
}

if (strays.length > 0) {
    console.error('\n✗ ficheiros em tests/js/ que NINGUÉM corre (nem terminam em .test.mjs nem estão declarados como auxiliares):');
    for (const s of strays) console.error(`    ${s}`);
    console.error('  Ou lhes dás o sufixo .test.mjs (e passam a correr), ou os declaras em HELPERS aqui.');
}

// O que sobra na cache depois desta corrida é de outras corridas (a decorrer
// agora, ou restos de antes do LF-100431). Só se avisa: apagar aqui podia levar
// os bundles de uma corrida paralela noutro worktree.
const LEFTOVER_WARN = 200;
const leftover = readdirSync(BUNDLE_CACHE).filter((n) => join(BUNDLE_CACHE, n) !== runDir).length;
if (leftover > LEFTOVER_WARN) {
    console.error(`\n⚠ ${BUNDLE_CACHE} tem ${leftover} entradas (limite de aviso: ${LEFTOVER_WARN}). `
        + 'Esta corrida limpou as suas; o resto são restos antigos ou corridas paralelas (LF-100431).');
}

if (broken.length > 0 || strays.length > 0 || silent.length > 0) process.exit(1);
console.log('\n✓ toda a pasta tests/js/ correu e passou.');
