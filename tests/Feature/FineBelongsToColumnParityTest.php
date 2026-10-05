<?php

namespace Tests\Feature;

use App\Models\BankFine;
use App\Services\SimulationMapService;
use Tests\TestCase;

/**
 * LF-100411 — «esta FINE ainda é desta coluna do mapa?» vive em dois lados:
 * SimulationMapService::fineBelongsToColumn() (PHP — o FineReportWriter exclui
 * o banco do rascunho da Mida) e simFineBelongsToColumn (JS — o aviso junto ao
 * rascunho e a confirmação do «Enviar» do relatório ao cliente). Se divergirem,
 * o servidor exclui um banco sem a página avisar (o defeito do card).
 *
 * Os casos estão em tests/js/fixtures/fineBelongsToColumn.json; o teste JS
 * (fineOrphanBelongsToColumn.test.mjs) corre a mesma tabela.
 */
class FineBelongsToColumnParityTest extends TestCase
{
    public function test_php_rule_answers_every_shared_case(): void
    {
        $cases = json_decode(file_get_contents(base_path('tests/js/fixtures/fineBelongsToColumn.json')), true);

        $this->assertIsArray($cases);
        $this->assertGreaterThanOrEqual(8, count($cases));

        foreach ($cases as $case) {
            $fine = (new BankFine)->forceFill($case['fine']);
            $this->assertSame(
                $case['belongs'],
                SimulationMapService::fineBelongsToColumn($fine, $case['column']),
                $case['case']
            );
        }
    }

    public function test_js_mirror_keeps_the_three_branches_of_the_php_rule(): void
    {
        $src = file_get_contents(base_path('resources/js/lib/simulationMap.js'));

        $this->assertSame(1, preg_match('/export function simFineBelongsToColumn\(fine, column\) \{(.*?)\n\}/s', $src, $m));
        $this->assertStringContainsString('simBankMatches(fine?.bank_name, column)', $m[1]);
        $this->assertStringContainsString('simBankNormalize(fine.offer_label) === norm', $m[1]);
        $this->assertStringContainsString("norm.startsWith(bank + ' ')", $m[1]);
        // E o cálculo dos órfãos usa-a.
        $this->assertStringContainsString('!simFineBelongsToColumn(source, name)', $src);
    }
}
