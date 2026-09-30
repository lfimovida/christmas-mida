// LF-100431 — a pasta temporária de cada bundle esbuild dos testes JS, que se
// APAGA SOZINHA quando o processo do teste termina.
//
// PORQUE EXISTE: ~38 ficheiros de tests/js empacotavam componentes para uma
// pasta nova `mkdtempSync(node_modules/.cache/lf-js-tests/<prefixo>-XXXX)` e
// nenhum a removia. Cada `npm run test:js` deixava centenas de MB; na noite de
// 29 para 30/09, com vários agentes a correr a suite (o node_modules dos
// worktrees é um symlink para o do checkout principal), a pasta chegou a 14 GB
// com o disco a 97%.
//
// COMO APAGA: no evento `exit` do processo, que o Node emite no fim normal, em
// `process.exit()`, numa asserção falhada de um script (exceção não apanhada) e
// numa promessa rejeitada sem `catch` — ou seja, DEPOIS de todos os `import()`
// dos bundles e também quando o teste falha. O `exit` é síncrono, por isso a
// limpeza é `rmSync`. Um SIGKILL (o timeout do run.mjs) salta o `exit`: para
// esse caso o run.mjs dá a cada corrida uma pasta própria
// (LF_JS_TESTS_RUN_DIR) e apaga-a no fim.
//
// O bundle continua DENTRO do projeto (node_modules/.cache): em /tmp o `import`
// do node não conseguia resolver o `react` que os testes deixam externo.
//
// REGRA: nenhum teste chama `mkdtempSync` nem escreve em `lf-js-tests` por
// conta própria — o bundleDirCleanup.test.mjs falha se alguém o fizer.
import { mkdirSync, mkdtempSync, rmSync } from 'node:fs';
import { join, dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

/** A pasta partilhada onde vivem os bundles temporários dos testes JS. */
export const BUNDLE_CACHE = join(root, 'node_modules', '.cache', 'lf-js-tests');

const created = [];

process.on('exit', () => {
    for (const dir of created) {
        try {
            rmSync(dir, { recursive: true, force: true });
        } catch {
            // Não se deixa uma falha de limpeza trocar o código de saída do
            // teste: o vermelho/verde tem de ser o do teste. O run.mjs apaga a
            // pasta da corrida por cima.
        }
    }
});

/**
 * Cria (e regista para apagar à saída do processo) uma pasta temporária para
 * um bundle.
 *
 * @param {string} prefix  prefixo do mkdtemp (ex.: 'page-')
 * @returns {string} o caminho absoluto da pasta criada
 */
export function bundleDir(prefix) {
    return createIn(process.env.LF_JS_TESTS_RUN_DIR || BUNDLE_CACHE, prefix);
}

function createIn(base, prefix) {
    mkdirSync(base, { recursive: true });
    const dir = mkdtempSync(join(base, prefix));
    created.push(dir);
    return dir;
}

/**
 * A pasta de uma corrida inteira do run.mjs: os filhos recebem-na em
 * LF_JS_TESTS_RUN_DIR e criam lá as suas; o run.mjs apaga-a no fim, o que
 * apanha também os ficheiros mortos por SIGKILL (que não chegam ao `exit`).
 * Fica aqui para que este seja o ÚNICO sítio de tests/js que chama
 * `mkdtempSync` (bundleDirCleanup.test.mjs).
 *
 * @returns {string} o caminho absoluto da pasta da corrida
 */
export function runBundleDir() {
    // Sempre na cache, mesmo que este processo tenha herdado uma pasta de
    // corrida: a de uma corrida não pode viver dentro da de outra.
    return createIn(BUNDLE_CACHE, 'run-');
}
