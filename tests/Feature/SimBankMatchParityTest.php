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

    /**
     * Revisão 28/08 (F3) — a regra da coluna do empréstimo ATUAL também vive
     * nos dois lados: BankNameMatcher::isCurrentLoan() (PHP — sugestão do
     * analyzeFine e baseline do FineReportWriter) e simBankIsCurrentLoan (JS —
     * dropdown de revisão e resolução da coluna de destino). A regra é UM
     * token: qualquer cabeçalho cujo normalizado contenha a palavra "atual"
     * é a situação atual do cliente, nunca um alvo de banco — senão uma
     * coluna renomeada "BCP ATUAL" recebia a FINE do BCP por cima da baseline.
     */
    public function test_the_js_current_loan_rule_mirrors_the_php_one(): void
    {
        $src = file_get_contents(base_path('resources/js/lib/simulationMap.js'));

        $this->assertNotFalse($src);
        $this->assertSame(
            1,
            preg_match('/export function simBankIsCurrentLoan\(name\) \{(.*?)\n\}/s', $src, $m),
            'simBankIsCurrentLoan not found in simulationMap.js'
        );

        // O MESMO token dos dois lados: \batual\b sobre o nome normalizado,
        // mais o pseudo-banco canónico exato.
        $this->assertStringContainsString('/\\batual\\b/', $m[1]);
        $this->assertStringContainsString("simBankCanonical(name) === 'ATUAL'", $m[1]);
        $this->assertStringContainsString('simBankNormalize(name)', $m[1]);

        // E o comportamento PHP que esse espelho fixa:
        $this->assertTrue(BankNameMatcher::isCurrentLoan('ATUAL'));
        $this->assertTrue(BankNameMatcher::isCurrentLoan('BCP ATUAL'));
        $this->assertFalse(BankNameMatcher::isCurrentLoan('BCP'));
        $this->assertFalse(BankNameMatcher::isCurrentLoan('Atualizado'));

        // O dropdown de revisão (Detail.jsx) e o índice da coluna de destino
        // usam o espelho JS — a fuga clássica seria voltarem ao teste antigo
        // `simBankCanonical(b) !== 'ATUAL'`, que deixa passar "BCP ATUAL".
        $detail = file_get_contents(base_path('resources/js/Pages/ProcessManagement/Detail.jsx'));
        $this->assertNotFalse($detail);
        $this->assertStringContainsString('.filter(b => b && !simBankIsCurrentLoan(b))', $detail);
        $this->assertStringContainsString(
            "simBankIsCurrentLoan(b) === targetIsCurrent",
            $src,
            'simBankColumnIndex must never resolve a bank target onto a current-loan column'
        );
    }
}
