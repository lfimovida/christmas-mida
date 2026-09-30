// LF-100431 — as pastas de bundle dos testes JS apagam-se, e ninguém volta a
// criar uma por fora do bundleDir.mjs.
//
//   npm run test:js
//
// PORQUE EXISTE. ~38 ficheiros de tests/js faziam
// `mkdtempSync(node_modules/.cache/lf-js-tests/<prefixo>-XXXX)` e nenhum a
// apagava: 14 GB numa noite, com o disco a 97%. A limpeza passou a estar num
// sítio só (tests/js/bundleDir.mjs, no evento `exit` do processo). Este teste
// guarda as duas metades:
//   1. COMPORTAMENTO — um processo filho cria uma pasta com o bundleDir, prova
//      que ela existe e tem um ficheiro, e morre de três maneiras (fim normal,
//      asserção falhada, promessa rejeitada). Depois de cada uma, a pasta tem
//      de ter desaparecido. É a prova de que a limpeza corre TAMBÉM quando o
//      teste falha.
//   2. INVENTÁRIO — nenhum outro ficheiro de tests/js chama `mkdtempSync` nem
//      escreve na cache `lf-js-tests` por conta própria: um teste novo copiado
//      do padrão antigo voltava a encher o disco em silêncio.
//
// Um SIGKILL (o timeout do run.mjs) salta o `exit`; isso cobre-o a pasta por
// corrida do run.mjs (LF_JS_TESTS_RUN_DIR), que não é testada aqui.

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join, relative, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { BUNDLE_CACHE } from './bundleDir.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const helperUrl = pathToFileURL(join(here, 'bundleDir.mjs')).href;

/**
 * Corre um processo filho que cria uma pasta de bundle, escreve lá um ficheiro,
 * imprime o caminho e termina com `ending`. Devolve o caminho e o código.
 */
function childCreatesDirAndEnds(ending) {
    const script = `
        import { writeFileSync, existsSync } from 'node:fs';
        import { join } from 'node:path';
        import { bundleDir } from ${JSON.stringify(helperUrl)};
        const dir = bundleDir('cleanup-probe-');
        writeFileSync(join(dir, 'bundle.mjs'), 'export default 1;');
        const mod = await import(new URL('file://' + join(dir, 'bundle.mjs')).href);
        process.stdout.write(JSON.stringify({ dir, existed: existsSync(dir), imported: mod.default }) + '\\n');
        ${ending}
    `;
    const res = spawnSync(process.execPath, ['--input-type=module', '-e', script], {
        encoding: 'utf8',
        // Sem pasta de corrida: a pasta nasce na cache partilhada, como quando
        // alguém corre um ficheiro de teste à mão (node tests/js/x.test.mjs).
        env: { ...process.env, LF_JS_TESTS_RUN_DIR: '' },
    });
    const line = res.stdout.trim().split('\n').pop();
    return { ...JSON.parse(line), status: res.status };
}

for (const [label, ending, expectedStatus] of [
    ['fim normal', '', 0],
    ['asserção falhada (script de asserções)', "throw new Error('asserção falhada de propósito');", 1],
    ['promessa rejeitada sem catch', "Promise.reject(new Error('rejeitada de propósito'));", 1],
]) {
    test(`bundleDir: a pasta existe durante o teste e desaparece no fim — ${label}`, () => {
        const r = childCreatesDirAndEnds(ending);
        // Âncora positiva: a pasta foi mesmo criada na cache, com o bundle, e
        // o import funcionou — senão «não existe no fim» não provava nada.
        assert.equal(r.existed, true, 'a pasta devia existir enquanto o teste corre');
        assert.equal(r.imported, 1, 'o bundle devia ser importável de dentro da pasta');
        assert.ok(r.dir.startsWith(BUNDLE_CACHE + sep), `a pasta devia nascer em ${BUNDLE_CACHE}: ${r.dir}`);
        assert.equal(r.status, expectedStatus, 'a limpeza não pode mudar o código de saída do teste');
        assert.equal(existsSync(r.dir), false, `a pasta ${r.dir} ficou para trás depois de «${label}»`);
    });
}

test('bundleDir: dentro do run.mjs a pasta nasce na pasta da corrida', () => {
    // O run.mjs passa LF_JS_TESTS_RUN_DIR aos filhos; quando este ficheiro
    // corre à mão não há pasta de corrida e o teste não tem o que verificar.
    const runDir = process.env.LF_JS_TESTS_RUN_DIR;
    if (!runDir) return;
    assert.ok(runDir.startsWith(BUNDLE_CACHE + sep), `a pasta da corrida devia estar em ${BUNDLE_CACHE}: ${runDir}`);
    assert.equal(existsSync(runDir), true, 'a pasta da corrida devia existir enquanto a corrida decorre');
});

test('inventário: só o bundleDir.mjs cria pastas temporárias em tests/js', () => {
    const files = readdirSync(here, { withFileTypes: true, recursive: true })
        .filter((e) => e.isFile() && /\.(mjs|jsx?)$/.test(e.name))
        .map((e) => relative(here, join(e.parentPath ?? e.path, e.name)).split(sep).join('/'));

    // Âncora positiva: o varrimento vê a pasta (há dezenas de testes) e o
    // padrão apanha o próprio helper — senão uma regex partida dava verde.
    const offends = (src) => /\bmkdtempSync\s*\(/.test(src) || /['"]lf-js-tests['"]/.test(src);
    assert.ok(files.length > 50, `o varrimento só viu ${files.length} ficheiros`);
    assert.ok(offends(readFileSync(join(here, 'bundleDir.mjs'), 'utf8')), 'o padrão não apanha o próprio bundleDir.mjs');

    // Este ficheiro fala dos padrões em comentários, mas não os usa.
    const self = relative(here, fileURLToPath(import.meta.url)).split(sep).join('/');
    const offenders = files
        .filter((f) => f !== 'bundleDir.mjs' && f !== self)
        .filter((f) => offends(readFileSync(join(here, f), 'utf8')));
    assert.deepEqual(
        offenders,
        [],
        'estes ficheiros criam pastas temporárias por conta própria, e ninguém as apaga — usar bundleDir() de ./bundleDir.mjs',
    );
});
