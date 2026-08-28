<?php

namespace Tests\Unit;

use App\Services\CreditSimulatorService;
use Tests\TestCase;

/**
 * LF-264 — o motor do simulador de crédito genérico.
 *
 * Anuidade validada contra um triplo conhecido; IMT contra as fronteiras da
 * tabela 2026 (Ofício Circulado n.º 40129/2026, HPP Continente), incluindo o
 * exemplo publicado de €150.000 → €1.008,98; e paridade com a biblioteca
 * partilhada simulationMap.js — os totais que o frontend calcula a partir do
 * payload têm de bater certo com o que o serviço quis dizer.
 */
class CreditSimulatorServiceTest extends TestCase
{
    // ---------------------------------------------------------------- anuidade

    public function test_annuity_payment_matches_the_known_triple(): void
    {
        // Triplo clássico: 100.000 € a TAN 3% por 360 meses → 421,60 €/mês.
        $this->assertSame(421.60, CreditSimulatorService::annuityPayment(100000, 3.0, 360));
    }

    public function test_annuity_payment_at_zero_rate_is_straight_division(): void
    {
        $this->assertSame(500.0, CreditSimulatorService::annuityPayment(150000, 0.0, 300));
    }

    public function test_annuity_payment_guards_degenerate_inputs(): void
    {
        $this->assertSame(0.0, CreditSimulatorService::annuityPayment(0, 3.0, 360));
        $this->assertSame(0.0, CreditSimulatorService::annuityPayment(100000, 3.0, 0));
    }

    // ---------------------------------------------------------------- IMT 2026

    public function test_imt_is_zero_up_to_the_first_bracket_limit(): void
    {
        $this->assertSame(0.0, CreditSimulatorService::imt(50000));
        $this->assertSame(0.0, CreditSimulatorService::imt(106346));
    }

    public function test_imt_just_above_the_exemption_is_marginal(): void
    {
        // 106.347 × 2% − 2.126,92 = 0,02 — a parcela a abater faz a taxa ser
        // efetivamente marginal na fronteira.
        $this->assertSame(0.02, CreditSimulatorService::imt(106347));
    }

    public function test_imt_matches_the_published_150k_example(): void
    {
        // Exemplo publicado para 2026: 150.000 € → 1.008,98 €.
        $this->assertSame(1008.98, CreditSimulatorService::imt(150000));
    }

    public function test_imt_is_continuous_at_the_interior_bracket_edges(): void
    {
        // Fronteira 145.470 (2% → 5%): as parcelas a abater garantem
        // continuidade ao cêntimo.
        $this->assertSame(782.48, CreditSimulatorService::imt(145470));
        $this->assertSame(782.53, CreditSimulatorService::imt(145471));

        // Fronteira 330.539 (7% → 8%).
        $this->assertSame(12679.77, CreditSimulatorService::imt(330539));
    }

    public function test_imt_switches_to_the_single_rates_at_the_top(): void
    {
        // Último escalão marginal…
        $this->assertSame(39115.21, CreditSimulatorService::imt(660982));
        // …e logo acima passa a taxa única de 6% (salto por desenho da tabela).
        $this->assertSame(39658.98, CreditSimulatorService::imt(660983));
        // Acima de 1.150.853 → taxa única 7,5%.
        $this->assertSame(150000.0, CreditSimulatorService::imt(2000000));
    }

    // ---------------------------------------------------------------- IMT+Selo

    public function test_deed_taxes_combine_imt_and_both_stamp_duties(): void
    {
        // Aquisição 200.000 / empréstimo 180.000 / 30 anos:
        //  IMT(200.000) = 200.000×7% − 10.457,96 = 3.542,04
        //  Selo aquisição 0,8% × 200.000 = 1.600,00
        //  Selo crédito 0,6% × 180.000 = 1.080,00
        $this->assertSame(6222.04, CreditSimulatorService::deedTaxes(180000, 200000, 30));
    }

    public function test_deed_taxes_without_acquisition_are_credit_stamp_only(): void
    {
        // Transferência/consolidação: sem valor de aquisição não há IMT nem
        // selo de aquisição — só o selo do crédito.
        $this->assertSame(1080.0, CreditSimulatorService::deedTaxes(180000, null, 30));
    }

    public function test_deed_taxes_skip_the_credit_stamp_under_five_years(): void
    {
        $this->assertSame(0.0, CreditSimulatorService::deedTaxes(50000, null, 3));
    }

    // ------------------------------------------------- paridade simulationMap

    /**
     * O payload de cada cenário tem exatamente as chaves que
     * simScenarioFromBackend (resources/js/lib/simulationMap.js) mapeia — se
     * uma faltar, a coluna do frontend fica vazia em silêncio.
     */
    public function test_scenarios_carry_the_exact_backend_shape_the_js_lib_maps(): void
    {
        $scenarios = (new CreditSimulatorService)->buildScenarios(150000, 200000, 30, 25.50);

        $this->assertSame(
            ['variavel_6m', 'variavel_12m', 'mista', 'fixa'],
            array_column($scenarios, 'type')
        );

        $expectedKeys = [
            'bank_name', 'valor_aquisicao', 'loan_amount', 'prestacao', 'duracao',
            'seguro_vida', 'seguro_vida_fonte', 'multirriscos', 'outras_obrigacoes',
            'custos_operacao', 'impostos_escritura', 'spread', 'euribor', 'estrutura_taxa',
        ];
        foreach ($scenarios as $scenario) {
            $this->assertCount(1, $scenario['banks']);
            foreach ($expectedKeys as $key) {
                $this->assertArrayHasKey($key, $scenario['banks'][0], "cenário {$scenario['type']} sem '$key'");
            }
        }
    }

    /**
     * Paridade de cálculo com simulationMap.js para um cenário conhecido: as
     * vistas Mensal/Anual/Até-ao-fim do frontend são derivações puras do
     * payload (recorrentes ×12 / ×12×duração + custos únicos), replicadas aqui
     * com a mesma semântica (simParseNum/simRecurringTotal/simTotalValue).
     */
    public function test_view_totals_derived_like_the_js_lib_match_the_service_inputs(): void
    {
        $scenarios = (new CreditSimulatorService)->buildScenarios(150000, 200000, 30, 25.50);
        $fixa = collect($scenarios)->firstWhere('type', 'fixa');
        $bank = $fixa['banks'][0];

        $parse = fn (string $v) => (float) str_replace(',', '.', str_replace('.', '', $v));

        $prestacao = $parse($bank['prestacao']);
        $seguro = $parse($bank['seguro_vida']);
        $duracao = (float) $bank['duracao'];

        // A prestação do payload é a anuidade do serviço, ao cêntimo.
        $this->assertEqualsWithDelta(
            CreditSimulatorService::annuityPayment(150000, config('credit_simulator.rates.fixa_tan'), 360),
            $prestacao,
            0.001
        );
        $this->assertEqualsWithDelta(25.50, $seguro, 0.001);
        $this->assertSame(30.0, $duracao);

        // Vista Mensal (simRecurringTotal: prestação + seguros).
        $mensal = $prestacao + $seguro;
        // Vista Anual = ×12; Até-ao-fim = ×12×duração + custos únicos.
        $onetime = $parse($bank['outras_obrigacoes']) + $parse($bank['custos_operacao']) + $parse($bank['impostos_escritura']);
        $final = $mensal * 12 * $duracao + $onetime;

        $this->assertEqualsWithDelta($mensal * 12, ($prestacao + $seguro) * 12, 0.001);
        // Os custos únicos do payload são os do motor: contratuais + DPA + IMT/Selo.
        $this->assertEqualsWithDelta(
            config('credit_simulator.onetime.custos_contratuais')
                + config('credit_simulator.onetime.dpa')
                + CreditSimulatorService::deedTaxes(150000, 200000, 30),
            $onetime,
            0.001
        );
        $this->assertGreaterThan(0, $final);
    }

    /**
     * Regra D2: nos cenários variáveis e misto a estrutura da taxa é
     * comunicada por extenso; nunca há uma segunda prestação "futura".
     */
    public function test_variable_scenarios_communicate_the_rate_structure_textually(): void
    {
        $scenarios = (new CreditSimulatorService)->buildScenarios(150000, null, 30, null);

        foreach ($scenarios as $scenario) {
            $bank = $scenario['banks'][0];
            $this->assertNotSame('', $bank['estrutura_taxa'], "cenário {$scenario['type']} sem estrutura da taxa");
            // Uma única prestação por cenário — a do período inicial.
            $this->assertIsFloat($scenario['prestacao']);
        }

        $mista = collect($scenarios)->firstWhere('type', 'mista');
        $this->assertStringContainsString('Euribor', $mista['banks'][0]['estrutura_taxa']);
        $this->assertStringContainsString('conforme a Euribor em vigor', $mista['banks'][0]['estrutura_taxa']);
    }

    public function test_missing_insurance_quote_leaves_the_row_blank_not_zero(): void
    {
        $scenarios = (new CreditSimulatorService)->buildScenarios(150000, null, 30, null);
        $bank = $scenarios[0]['banks'][0];

        $this->assertSame('', $bank['seguro_vida']);
        $this->assertSame('', $bank['seguro_vida_fonte']);
    }

    public function test_quoted_insurance_is_tagged_with_the_lf_provenance(): void
    {
        $scenarios = (new CreditSimulatorService)->buildScenarios(150000, null, 30, 23.45);
        $bank = $scenarios[0]['banks'][0];

        $this->assertSame('23,45', $bank['seguro_vida']);
        $this->assertSame('simulador_lf', $bank['seguro_vida_fonte']);
    }
}
