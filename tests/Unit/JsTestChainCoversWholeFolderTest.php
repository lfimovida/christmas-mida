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
 *
 * A revisão adversarial do #352 chegou depois da fusão e encontrou dois buracos
 * NESTA rede, os dois corrigidos aqui: o `str_starts_with` que aceitava
 * `node tests/js/run.mjs || true` (A1) e a varredura não recursiva, que deixava
 * `mkdir` + `mv` esconder um terço da suite das duas redes ao mesmo tempo (A2).
 * Uma rede com um buraco é pior do que nenhuma, porque se confia nela.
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

    /**
     * Ficheiros em tests/js/, RECURSIVAMENTE, em caminhos relativos à pasta.
     *
     * O `scandir` não descia a subpastas (revisão do #352, A2): um
     * `mkdir tests/js/arquivo` seguido de `mv` tirava ficheiros das DUAS redes
     * de uma vez — não contavam como testes nem como *strays*. Medido: 10 dos
     * 32 movidos, incluindo os dois vermelhos, e as duas redes verdes.
     *
     * Lista TUDO, e não só os `.mjs`, para as duas redes concordarem sobre o
     * que é "um ficheiro que ninguém corre": o corredor já trata qualquer
     * ficheiro não-`.mjs` como *stray*, e a rede PHP olhava só para `.mjs`.
     */
    private function jsFolder(): array
    {
        $dir = $this->repoRoot() . '/tests/js';
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        $all = [];
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $all[] = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            }
        }
        sort($all);

        return [
            'all' => $all,
            'tests' => array_values(array_filter($all, fn ($f) => str_ends_with($f, '.test.mjs'))),
        ];
    }

    /**
     * Auxiliares declarados no HELPERS do corredor — fonte de verdade única.
     *
     * Lê QUALQUER extensão e já não só `.mjs` (LF-100296). As duas redes
     * tratam como *stray* qualquer ficheiro da pasta que não seja um teste,
     * seja qual for a extensão — mas este leitor só reconhecia auxiliares
     * `.mjs`, por isso um auxiliar declarado com outra extensão ficava
     * declarado do lado do corredor e *stray* deste lado, e não havia forma de
     * o calar sem o tirar da pasta. Apanhado com a página de fixture `.jsx` do
     * teste de layout do aviso de cookies.
     */
    private function declaredHelpers(): array
    {
        $src = file_get_contents($this->repoRoot() . '/tests/js/run.mjs');
        $this->assertSame(
            1,
            preg_match('/const HELPERS = new Set\(\[(.*?)\]\)/s', $src, $m),
            'o corredor tem de continuar a declarar os auxiliares num `const HELPERS = new Set([...])`'
        );
        // Exige-se uma extensão (e não um `[^']+` à solta) para continuar a ler
        // nomes de ficheiro e não qualquer texto entre plicas que apareça lá
        // dentro.
        preg_match_all("/'([^']+\.[A-Za-z0-9]+)'/", $m[1], $names);

        return $names[1];
    }

    public function test_the_test_js_script_delegates_to_the_folder_runner(): void
    {
        $scripts = $this->packageScripts();

        $this->assertArrayHasKey('test:js', $scripts, 'o package.json deixou de ter um `test:js`');
        // IGUALDADE EXACTA, e não `str_starts_with` (revisão do #352, A1). A
        // folga entrou "para permitir opções ao corredor", mas o run.mjs não lê
        // o `process.argv` — não há opção nenhuma para permitir. O que a folga
        // permitia mesmo era isto:
        //
        //     "test:js": "node tests/js/run.mjs || true"
        //
        // que faz as quatro redes passarem e a cadeia sair a 0 com ficheiros
        // vermelhos lá dentro. Medido. E não é hipótese de laboratório: o #352
        // deixou dois vermelhos de propósito, e `|| true` é o gesto mais
        // tentador de quem quiser uma execução limpa — a mesma armadilha do
        // `build`-`||`-mask que já mordeu este repositório.
        //
        // Se um dia o corredor passar mesmo a aceitar uma opção, acrescenta-se
        // aqui a forma exata permitida (uma lista de valores aceites), nunca um
        // prefixo: um prefixo aceita tudo o que venha a seguir, incluindo
        // operadores de shell.
        $this->assertSame(
            'node tests/js/run.mjs',
            $scripts['test:js'],
            'o `test:js` tem de ser exatamente a delegação no corredor que percorre a pasta; '
            . "está: {$scripts['test:js']}. Qualquer sufixo (`|| true`, `; exit 0`, um `&&` com "
            . 'outro ficheiro) volta a deixar testes de fora ou a calar os que falham.'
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
            . 'Ou terminam em `.test.mjs` (e o corredor apanha-os), ou são declarados no HELPERS '
            . 'do tests/js/run.mjs — com a subpasta no nome, se estiverem numa.'
        );
    }

    public function test_the_folder_actually_holds_tests(): void
    {
        // Uma pasta vazia (ou um sufixo mudado em massa) também deixa a cadeia
        // verde a correr nada. O piso mínimo obriga a que a falha apareça.
        //
        // O piso É 45 e já não 32 (LF-100172). A REGRA, que é o que interessa
        // quando este número envelhecer: o piso fica DOIS abaixo da contagem
        // real (hoje 47). Dois tolera a remoção deliberada de um ficheiro ou
        // dois — acontece, e não tem de partir a suite — e acende em qualquer
        // perda maior. Quem acrescentar ficheiros sobe este número com eles;
        // subi-lo é uma linha, e descobrir a perda meses depois não é.
        //
        // E ENVELHECEU DUAS VEZES ([[LF-100299]]). Primeiro 20 contra 34, que a
        // revisão do #352 corrigiu; depois 32 contra 45, corrigido aqui. Treze
        // abaixo escondia até treze ficheiros sem acender nada — medido: tirar
        // três da pasta deixava isto verde.
        //
        // DUAS DERIVAS NA MESMA REDE dizem que o problema não é o número, é que
        // ninguém o sobe ao acrescentar ficheiros. A regra está escrita aqui ao
        // lado desde a primeira vez e isso, por si, já falhou duas vezes — o
        // próximo a mexer nisto que não conte com a regra ser lida. Uma saída
        // barata seria esta asserção acender TAMBÉM quando a folga passa de
        // três (a deriva denuncia-se quando aparece, em vez de se esperar por
        // uma perda), mas isso é pensamento à parte e não se faz neste cartão.
        $this->assertGreaterThanOrEqual(
            45,
            count($this->jsFolder()['tests']),
            'tests/js/ tem muito menos testes do que o esperado — o sufixo mudou, a pasta '
            . 'esvaziou-se, ou os ficheiros foram para onde o corredor não os vê.'
        );
    }
}
