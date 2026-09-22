<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * LF-100279 — a rede que apanha o ficheiro de teste que ninguém corre.
 *
 * O `npm run test:js` era uma cadeia de `&&` com os nomes dos ficheiros
 * escritos à mão: 31 ficheiros em `tests/js/`, 12 na cadeia. Os outros 19 nunca
 * corriam — e um ficheiro que ninguém corre parece um ficheiro que passa, por
 * isso o comando dizia VERDE sobre dois terços do que existia. Foi assim que o
 * `bankChoiceMissingValues` e o `simulationMap` ficaram escondidos ([[LF-1423]])
 * e o `realEstateProcess` antes deles.
 *
 * O corredor (`tests/js/run.mjs`) percorre a pasta, por isso um ficheiro novo
 * entra sozinho na rede. O que este teste protege é o passo ANTERIOR: que
 * ninguém volte a pôr uma lista à mão no `package.json`. Não é hipotético — a
 * lista já tinha sido substituída por um `glob` uma vez (PR #345) e voltou a
 * aparecer escrita à mão ao resolver um conflito de `package.json` entre dois
 * PRs. Um conflito resolvido "à mão" num script é indistinguível de uma
 * decisão, e ninguém o revê linha a linha.
 *
 * Vive no PHPUnit de propósito: se o defeito voltasse a ser só do lado do JS, a
 * própria cadeia partida seria quem teria de o denunciar — e uma cadeia partida
 * não denuncia nada.
 */
class JsTestChainCoversWholeFolderTest extends TestCase
{
    private function repoRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private function packageScripts(): array
    {
        $json = json_decode(file_get_contents($this->repoRoot() . '/package.json'), true);
        $this->assertIsArray($json, 'package.json ilegível');

        return $json['scripts'] ?? [];
    }

    /** Ficheiros `.mjs` em tests/js/, e quais deles são testes. */
    private function jsFolder(): array
    {
        $dir = $this->repoRoot() . '/tests/js';
        $all = array_values(array_filter(scandir($dir), fn ($f) => str_ends_with($f, '.mjs')));
        sort($all);

        return [
            'all' => $all,
            'tests' => array_values(array_filter($all, fn ($f) => str_ends_with($f, '.test.mjs'))),
        ];
    }

    /** Auxiliares declarados no HELPERS do corredor — fonte de verdade única. */
    private function declaredHelpers(): array
    {
        $src = file_get_contents($this->repoRoot() . '/tests/js/run.mjs');
        $this->assertSame(
            1,
            preg_match('/const HELPERS = new Set\(\[(.*?)\]\)/s', $src, $m),
            'o corredor tem de continuar a declarar os auxiliares num `const HELPERS = new Set([...])`'
        );
        preg_match_all("/'([^']+\.mjs)'/", $m[1], $names);

        return $names[1];
    }

    public function test_the_test_js_script_delegates_to_the_folder_runner(): void
    {
        $scripts = $this->packageScripts();

        $this->assertArrayHasKey('test:js', $scripts, 'o package.json deixou de ter um `test:js`');
        // `str_starts_with` e não igualdade: acrescentar uma opção ao corredor é
        // legítimo; o que não pode voltar é a cadeia começar por nomes de
        // ficheiros (garantido pelo teste da enumeração, a seguir).
        $this->assertTrue(
            str_starts_with($scripts['test:js'], 'node tests/js/run.mjs'),
            'o `test:js` tem de delegar no corredor que percorre a pasta (tests/js/run.mjs); '
            . "está: {$scripts['test:js']}. Qualquer outra coisa volta a deixar ficheiros de "
            . 'fora sem ninguém dar por isso.'
        );
    }

    public function test_no_npm_script_enumerates_individual_js_test_files(): void
    {
        // A regressão concreta: alguém volta a escrever os nomes um a um, aqui
        // ou num script vizinho (`test:js:ci`, …). O nome do ficheiro é a
        // assinatura da lista à mão, independentemente do script onde apareça.
        foreach ($this->packageScripts() as $name => $command) {
            $this->assertSame(
                0,
                preg_match_all('/tests\/js\/[A-Za-z0-9_]+\.test\.mjs/', (string) $command),
                "o script `{$name}` nomeia ficheiros de tests/js/ um a um: {$command}"
            );
        }
    }

    public function test_every_mjs_file_in_tests_js_is_either_a_test_or_a_declared_helper(): void
    {
        $folder = $this->jsFolder();
        $helpers = $this->declaredHelpers();

        $strays = array_values(array_diff($folder['all'], $folder['tests'], $helpers));

        $this->assertSame(
            [],
            $strays,
            'ficheiro(s) em tests/js/ que ninguém corre: ' . implode(', ', $strays) . '. '
            . 'Ou terminam em `.test.mjs` (e o corredor apanha-os), ou são declarados no HELPERS do tests/js/run.mjs.'
        );
    }

    public function test_the_folder_actually_holds_tests(): void
    {
        // Uma pasta vazia (ou um sufixo mudado em massa) também deixa a cadeia
        // verde a correr nada. O piso mínimo obriga a que a falha apareça.
        $this->assertGreaterThan(
            20,
            count($this->jsFolder()['tests']),
            'tests/js/ tem muito menos testes do que o esperado — o sufixo mudou ou a pasta esvaziou-se.'
        );
    }
}
