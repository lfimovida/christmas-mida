<?php

namespace Tests\Feature;

use App\Support\BankNameMatcher;
use Tests\TestCase;

/**
 * A identidade canónica de banco vive em DOIS sítios: BankNameMatcher::ALIASES
 * (PHP — mismatch/sugestão no analyzeFine, página pública de escolha) e
 * SIM_BANK_ALIASES em resources/js/lib/simulationMap.js (JS — resolução da
 * coluna de destino no editor do mapa). As duas tabelas respondem à mesma
 * pergunta em superfícies diferentes; se divergirem, a coluna sugerida pelo
 * servidor e a coluna onde o editor escreve podem ser bancos DIFERENTES.
 *
 * Este teste força qualquer alteração (ex.: o alias "caixa agricola" da
 * LF-1108) a ser feita nos dois lados.
 */
class SimBankMatchParityTest extends TestCase
{
    public function test_the_js_alias_table_mirrors_the_php_one(): void
    {
        $src = file_get_contents(base_path('resources/js/lib/simulationMap.js'));

        $this->assertNotFalse($src);
        $this->assertSame(
            1,
            preg_match('/export const SIM_BANK_ALIASES = \{(.*?)\n\};/s', $src, $m),
            'SIM_BANK_ALIASES not found in simulationMap.js'
        );

        preg_match_all("/([A-Z]+):\s*\[([^\]]*)\]/", $m[1], $rows, PREG_SET_ORDER);

        $jsAliases = [];
        foreach ($rows as $row) {
            preg_match_all("/'([^']*)'/", $row[2], $vals);
            $jsAliases[$row[1]] = $vals[1];
        }

        $this->assertSame(
            BankNameMatcher::ALIASES,
            $jsAliases,
            'BankNameMatcher::ALIASES (PHP) and SIM_BANK_ALIASES (JS) diverged — update both sides together.'
        );
    }
}
