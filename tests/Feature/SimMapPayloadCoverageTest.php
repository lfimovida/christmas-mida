<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * PR #186 HIGH-4 — buildSimMapPayload() (Detail.jsx) is the SINGLE SOURCE OF
 * TRUTH for what an auto-save writes. Because updateSimulationMap() does
 * delete-then-recreate, any DB column the controller writes that the JS builder
 * does NOT emit would be nulled once a second by the auto-save.
 *
 * This test locks the controller's written-column set and asserts the JS builder
 * emits a field for every column it is responsible for. A future field addition
 * (e.g. #190/#207's type / seguroVidaFonte / impostosEscritura / estruturaTaxa)
 * that lands in the controller WITHOUT being folded into buildSimMapPayload will
 * fail this test — a review gate, by design.
 */
class SimMapPayloadCoverageTest extends TestCase
{
    private function controllerCreateColumns(): array
    {
        $src = file_get_contents(app_path('Http/Controllers/ProcessManagementController.php'));

        // Isolate updateSimulationMap()'s method body.
        $start = strpos($src, 'public function updateSimulationMap(');
        $this->assertNotFalse($start, 'updateSimulationMap not found');
        $next = strpos($src, 'public function ', $start + 10);
        $body = substr($src, $start, $next - $start);

        // The one FundingSimulationMap::create([ ... ]) block inside it.
        $this->assertSame(1, preg_match('/FundingSimulationMap::create\(\[(.*?)\]\);/s', $body, $m),
            'expected exactly one FundingSimulationMap::create([...]) in updateSimulationMap');

        preg_match_all("/'([a-z_]+)'\s*=>/", $m[1], $keys);
        return array_values(array_unique($keys[1]));
    }

    private function builderSource(): string
    {
        $src = file_get_contents(base_path('resources/js/Pages/ProcessManagement/Detail.jsx'));
        $start = strpos($src, 'function buildSimMapPayload(');
        $this->assertNotFalse($start, 'buildSimMapPayload not found');
        // Exactly the function: up to the next declaration. A fixed-length slice
        // silently truncated the tail as the builder grew (LF-1150 added two
        // fields), which would turn a real regression into a green test.
        $end = strpos($src, 'function simMapPayloadKey(', $start);
        $this->assertNotFalse($end, 'simMapPayloadKey not found (it follows the builder)');
        return substr($src, $start, $end - $start);
    }

    /**
     * Change-detector: the exact set of columns updateSimulationMap writes.
     * If this fails, a column was added/removed — you MUST fold it into
     * buildSimMapPayload() (and simMapPayloadKey) in Detail.jsx too, or the
     * auto-save will null it. See PR #186 HIGH-4.
     */
    public function test_controller_writes_the_expected_column_set(): void
    {
        $expected = [
            'proposal_id', 'scenario_index', 'scenario_name', 'loan_amount',
            'valor_aquisicao', 'bank_name', 'source_bank_fine_id', 'mensalidade',
            'prestacao', 'duracao', 'seguro_vida', 'seguro_vida_fonte',
            'multirriscos', 'outras_obrigacoes',
            'custos_operacao', 'impostos_escritura', 'impostos_escritura_comum',
            'impostos_escritura_proprio', 'impostos_escritura_fonte', 'despesas_totais', 'spread',
            'euribor', 'scenario_type', 'estrutura_taxa', 'scenario_key',
        ];
        sort($expected);
        $actual = $this->controllerCreateColumns();
        sort($actual);

        $this->assertSame($expected, $actual,
            "updateSimulationMap()'s written columns changed. Any new column MUST be "
            . "added to buildSimMapPayload() (and simMapPayloadKey) in Detail.jsx, or the "
            . "delete-then-recreate auto-save will null it once a second (PR #186 HIGH-4).");
    }

    /**
     * The JS builder must emit a field for every column it owns. Structural
     * columns (proposal_id, scenario_index) come from the loop/relationship, and
     * `mensalidade` is a pre-existing derived column (from valorCredito) that the
     * editor UI does not expose — both are documented exceptions.
     */
    public function test_builder_emits_a_field_for_every_owned_column(): void
    {
        $builder = $this->builderSource();

        // DB column => token that must appear in buildSimMapPayload.
        $ownedColumnToBuilderToken = [
            'scenario_name'     => 'name:',            // scenario-level name
            'scenario_type'     => 'type: s.type',     // um dos cinco cenários de taxa (#190)
            'scenario_key'      => 'key: s.key',       // LF-1467: cenário extra do mesmo tipo
            'bank_name'         => 'name: bankName',   // per-bank name
            // LF-100233 — qual BankFine preencheu esta coluna, se alguma.
            'source_bank_fine_id' => 'sourceBankFineId:',
            'loan_amount'       => 'loan_amount:',
            'valor_aquisicao'   => 'valorAquisicao:',
            'prestacao'         => 'prestacao:',
            'duracao'           => 'duracao:',
            'seguro_vida'       => 'seguroVida:',
            'seguro_vida_fonte' => 'seguroVidaFonte:',
            'multirriscos'      => 'multirriscos:',
            'outras_obrigacoes' => 'outrasObrigacoes:',
            'custos_operacao'   => 'custosOperacao:',
            'impostos_escritura' => 'impostosEscritura:',
            // LF-1150 — o valor comum do cenário e a marca de "valor próprio"
            // desta coluna. Sem ambos no payload, o auto-save anulava-os uma vez
            // por segundo e os impostos voltavam a ser de uma só coluna.
            'impostos_escritura_comum' => 'impostos_escritura_comum:',
            'impostos_escritura_proprio' => 'impostosEscrituraProprio:',
            // LF-1163 — a célula traz o nosso cálculo de IMT + Selo.
            'impostos_escritura_fonte' => 'impostosEscrituraFonte:',
            'despesas_totais'   => 'despesasTotais:',
            'spread'            => 'spread:',
            'euribor'           => 'euribor:',
            'estrutura_taxa'    => 'estruturaTaxa:',
        ];

        foreach ($ownedColumnToBuilderToken as $column => $token) {
            $this->assertStringContainsString($token, $builder,
                "buildSimMapPayload() is missing the field for column '{$column}' "
                . "(expected token '{$token}'). Auto-save would null this column (PR #186 HIGH-4).");
        }

        // Every controller column is either builder-owned or a documented exception.
        $structuralOrDerived = ['proposal_id', 'scenario_index', 'mensalidade'];
        $accountedFor = array_merge(array_keys($ownedColumnToBuilderToken), $structuralOrDerived);
        foreach ($this->controllerCreateColumns() as $column) {
            $this->assertContains($column, $accountedFor,
                "Column '{$column}' is written by the controller but is neither emitted by "
                . "buildSimMapPayload() nor a documented structural/derived exception. Fold it "
                . "into the builder or add it to the exception list with a reason (PR #186 HIGH-4).");
        }
    }
}
