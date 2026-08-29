<?php

namespace Tests\Unit;

use App\Services\CreditSimulatorService;
use Tests\TestCase;

/**
 * LF-264 — o motor do simulador de crédito genérico.
 *
 * O que estes testes fixam e o que NÃO fixam:
 *  - a anuidade é validada contra um triplo conhecido;
 *  - o IMT é validado como ALGORITMO (marginalidade dentro de cada escalão,
 *    continuidade nas fronteiras, taxa única no topo). Os VALORES da tabela de
 *    2026 são um pressuposto da casa por confirmar pela L&F, e um teste que os
 *    relesse da config nunca poderia falhar — por isso não existe;
 *  - o Imposto do Selo do crédito é cobrado nos DOIS regimes de prazo;
 *  - a paridade com simulationMap.js é fixada por um ficheiro de fixture
 *    partilhado (tests/fixtures/credit_simulator_scenarios.json): este teste
 *    prova que o motor PRODUZ esse payload, e tests/js/simulationMap.test.mjs
 *    prova que a biblioteca JS, a correr mesmo, deriva dele os totais
 *    esperados. Mexer num dos lados parte um dos dois testes.
 */
class CreditSimulatorServiceTest extends TestCase
{
    /**
     * Pressupostos de taxa/custos do FIXTURE. Fixados aqui para que uma
     * variável de ambiente (CREDIT_SIM_*) não faça o teste falhar por motivos
     * que nada têm a ver com o código.
     */
    private function pinFixtureConfig(): void
    {
        config()->set('credit_simulator.rates', [
            'euribor_6m' => 2.75,
            'euribor_12m' => 2.95,
            'spread' => 0.90,
            'mista_tan_fixa' => 3.10,
            'mista_anos_fixos' => 2,
            'fixa_tan' => 3.30,
        ]);
        config()->set('credit_simulator.onetime', [
            'custos_contratuais' => 1000.0,
            'dpa' => 700.0,
        ]);
        // A TAEG do fixture depende de QUE encargos entram no cálculo, e isso
        // passou a ser configurável no backoffice (LF-264 A3). Fixado aqui nos
        // defaults, para o fixture não depender do que estiver na base de dados.
        config()->set('credit_simulator.taeg_charges', [
            'seguro_vida' => true,
            'custos_contratuais' => true,
            'dpa' => false,
            'imposto_selo_credito' => true,
            'impostos_aquisicao' => false,
        ]);
    }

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

    // ------------------------------------------------------- IMT (o ALGORITMO)

    /** Escalões marginais (com parcela a abater) da tabela configurada. */
    private function marginalBrackets(): array
    {
        return array_values(array_filter(
            config('credit_simulator.imt_hpp_continente'),
            fn ($b) => $b['abate'] !== null && $b['rate'] > 0
        ));
    }

    public function test_imt_is_zero_for_non_positive_values(): void
    {
        $this->assertSame(0.0, CreditSimulatorService::imt(0));
        $this->assertSame(0.0, CreditSimulatorService::imt(-1));
    }

    public function test_imt_is_zero_inside_the_exemption_bracket(): void
    {
        // O primeiro escalão é isento por construção (taxa 0): qualquer valor
        // dentro dele paga zero, seja qual for o limite que a L&F confirmar.
        $table = config('credit_simulator.imt_hpp_continente');
        $this->assertSame(0.0, $table[0]['rate'], 'o primeiro escalão do IMT deixou de ser isento');
        $limit = $table[0]['limit'];

        $this->assertSame(0.0, CreditSimulatorService::imt(1));
        $this->assertSame(0.0, CreditSimulatorService::imt($limit / 2));
        $this->assertSame(0.0, CreditSimulatorService::imt($limit));
    }

    public function test_imt_is_marginal_inside_every_marginal_bracket(): void
    {
        // Dentro de um escalão marginal, mais 1.000 € de aquisição custam
        // exatamente 1.000 × taxa do escalão. É esta a propriedade que faz do
        // IMT um imposto por escalões e não um degrau — e é independente dos
        // valores concretos da tabela.
        $previousLimit = 0.0;
        foreach (config('credit_simulator.imt_hpp_continente') as $bracket) {
            if ($bracket['abate'] === null || $bracket['rate'] <= 0) {
                // Isenção e escalões de taxa única têm testes próprios.
                $previousLimit = $bracket['limit'] ?? $previousLimit;

                continue;
            }
            $lo = $previousLimit + 1000.0;
            $hi = min($lo + 1000.0, $bracket['limit']);
            $this->assertGreaterThan($lo, $hi, 'escalão demasiado estreito para o teste');

            $delta = CreditSimulatorService::imt($hi) - CreditSimulatorService::imt($lo);
            $this->assertEqualsWithDelta(
                ($hi - $lo) * $bracket['rate'] / 100,
                $delta,
                0.01,
                sprintf('escalão até %s não é marginal à taxa de %s%%', $bracket['limit'], $bracket['rate'])
            );
            $previousLimit = $bracket['limit'];
        }
    }

    public function test_imt_is_continuous_across_every_marginal_bracket_edge(): void
    {
        // Na fronteira entre dois escalões marginais o imposto não pode saltar:
        // 1 € a mais de aquisição custa, no máximo, a taxa do escalão seguinte.
        // (Uma parcela a abater mal calculada aparece aqui como um degrau.)
        $brackets = $this->marginalBrackets();
        for ($i = 0; $i < count($brackets) - 1; $i++) {
            $limit = (float) $brackets[$i]['limit'];
            $next = $brackets[$i + 1];

            $jump = CreditSimulatorService::imt($limit + 1) - CreditSimulatorService::imt($limit);
            $this->assertGreaterThanOrEqual(0.0, $jump, "IMT desce ao passar {$limit}");
            $this->assertLessThanOrEqual(
                $next['rate'] / 100 + 0.01,
                $jump,
                sprintf('degrau de %.2f € ao passar a fronteira %s', $jump, $limit)
            );
        }
    }

    public function test_imt_applies_the_top_brackets_as_flat_rates(): void
    {
        // Os escalões do topo são de TAXA ÚNICA: sem parcela a abater, o
        // imposto é a taxa aplicada a todo o valor.
        $flat = array_values(array_filter(
            config('credit_simulator.imt_hpp_continente'),
            fn ($b) => $b['abate'] === null
        ));
        $this->assertNotEmpty($flat, 'a tabela deixou de ter escalões de taxa única');

        $marginal = $this->marginalBrackets();
        $previous = (float) $marginal[count($marginal) - 1]['limit'];
        foreach ($flat as $bracket) {
            $value = $bracket['limit'] !== null ? ($previous + $bracket['limit']) / 2 : $previous * 2;
            $this->assertEqualsWithDelta(
                $value * $bracket['rate'] / 100,
                CreditSimulatorService::imt($value),
                0.01,
                sprintf('escalão de taxa única %s%% não é plano', $bracket['rate'])
            );
            $previous = $bracket['limit'] !== null ? (float) $bracket['limit'] : $previous;
        }
    }

    // ---------------------------------------------------------------- IMT+Selo

    public function test_deed_taxes_combine_imt_and_both_stamp_duties(): void
    {
        // Aquisição 200.000 / empréstimo 180.000 / 30 anos: IMT + selo da
        // aquisição + selo do crédito, cada um vindo da sua fonte.
        $expected = CreditSimulatorService::imt(200000)
            + 200000 * config('credit_simulator.selo.aquisicao_pct') / 100
            + 180000 * config('credit_simulator.selo.credito_pct_5_ou_mais_anos') / 100;

        $this->assertSame(round($expected, 2), CreditSimulatorService::deedTaxes(180000, 200000, 30));
    }

    public function test_deed_taxes_without_acquisition_are_credit_stamp_only(): void
    {
        // Transferência/consolidação: sem valor de aquisição não há IMT nem
        // selo de aquisição — só o selo do crédito.
        $this->assertSame(1080.0, CreditSimulatorService::deedTaxes(180000, null, 30));
    }

    /**
     * M-2 — um crédito a menos de 5 anos PAGA selo (verba 17.1.2). A versão
     * anterior tinha um `>= 5` sem alternativa e devolvia 0,00 €.
     */
    public function test_deed_taxes_charge_the_short_term_credit_stamp_under_five_years(): void
    {
        $this->assertSame(250.0, CreditSimulatorService::deedTaxes(50000, null, 3));
        $this->assertSame(900.0, CreditSimulatorService::deedTaxes(180000, null, 4));
    }

    public function test_the_credit_stamp_switches_regime_at_five_years(): void
    {
        $short = config('credit_simulator.selo.credito_pct_ate_5_anos');
        $long = config('credit_simulator.selo.credito_pct_5_ou_mais_anos');

        $this->assertSame(round(100000 * $short / 100, 2), CreditSimulatorService::deedTaxes(100000, null, 4));
        $this->assertSame(round(100000 * $long / 100, 2), CreditSimulatorService::deedTaxes(100000, null, 5));
    }

    // -------------------------------------------- paridade com simulationMap.js

    /**
     * M-3 — paridade REAL, não uma reimplementação a comparar-se consigo
     * própria: o payload que o motor produz é gravado num fixture, e
     * tests/js/simulationMap.test.mjs corre a biblioteca JS de verdade sobre
     * ESSE ficheiro. Mudar o formato/valores do payload parte este teste;
     * mudar a semântica das vistas parte o teste JS.
     *
     * Regenerar o fixture (depois de uma mudança deliberada):
     *   php artisan tinker --execute="..."  — ou copiar o diff que este teste
     *   imprime, e voltar a correr o teste JS.
     */
    public function test_the_scenario_payload_matches_the_shared_js_fixture(): void
    {
        $this->pinFixtureConfig();

        $scenarios = (new CreditSimulatorService)->buildScenarios(150000, 200000, 30, [
            'variavel_6m' => 25.50,
            'variavel_12m' => 25.50,
            'mista' => 25.50,
            'fixa' => 25.50,
        ]);

        $encoded = json_encode($scenarios, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";

        $this->assertSame(
            file_get_contents(base_path('tests/fixtures/credit_simulator_scenarios.json')),
            $encoded,
            'O payload do motor divergiu do fixture partilhado com tests/js/simulationMap.test.mjs.'
        );
    }

    /**
     * Os totais que a biblioteca JS deriva do fixture, afirmados aqui com os
     * MESMOS literais que tests/js/simulationMap.test.mjs afirma. É este par de
     * números repetidos que faz a deriva partir alguma coisa.
     */
    public function test_the_fixture_totals_are_the_ones_the_js_test_asserts(): void
    {
        $this->pinFixtureConfig();

        $scenarios = (new CreditSimulatorService)->buildScenarios(150000, 200000, 30, ['fixa' => 25.50]);
        $fixa = collect($scenarios)->firstWhere('type', 'fixa');
        $bank = $fixa['banks'][0];

        $this->assertSame('656,93', $bank['prestacao']);   // 150.000 € / 30 anos / TAN 3,30%
        $this->assertSame('25,50', $bank['seguro_vida']);
        $this->assertSame('30', $bank['duracao']);
        $this->assertSame('1.000,00', $bank['outras_obrigacoes']);
        $this->assertSame('700,00', $bank['custos_operacao']);
        $this->assertSame('6.042,04', $bank['impostos_escritura']);

        // Vista Mensal: prestação + seguros (multirriscos vazio).
        $this->assertSame(682.43, round(656.93 + 25.50, 2));
        // Vista Anual: ×12. Até-ao-fim: ×12×duração + custos únicos da escritura.
        $this->assertSame(8189.16, round(682.43 * 12, 2));
        $this->assertSame(7742.04, round(1000.00 + 700.00 + 6042.04, 2));
        $this->assertSame(253416.84, round(682.43 * 12 * 30 + 7742.04, 2));
    }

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

    // ------------------------------------------------------- cenários / cotação

    /**
     * M-1 — o par (spread, TAN) que cada cenário publica é o par com que o
     * seguro tem de ser cotado. As definições são a fonte única: se alguém
     * mudar as células do mapa sem mudar a cotação (ou vice-versa), o prémio
     * volta a divergir do que a GC vê no mapa dela.
     */
    public function test_each_scenario_publishes_the_rate_pair_used_to_quote_the_insurance(): void
    {
        $this->pinFixtureConfig();

        $definitions = collect(CreditSimulatorService::scenarioDefinitions())->keyBy('type');
        $scenarios = collect((new CreditSimulatorService)->buildScenarios(150000, null, 30, null))->keyBy('type');

        $this->assertSame(
            ['variavel_6m', 'variavel_12m', 'mista', 'fixa'],
            $definitions->keys()->all()
        );

        foreach ($definitions as $type => $def) {
            $bank = $scenarios[$type]['banks'][0];
            // A célula "TAN" do mapa é o valor de 'euribor' enviado ao segurador.
            $this->assertSame(number_format($def['euribor'], 2, ',', '.').'%', $bank['euribor']);
            // A célula "Spread" é o valor de 'spread' — vazia na taxa fixa.
            $this->assertSame(
                $def['spread'] === null ? '' : number_format($def['spread'], 2, ',', '.').'%',
                $bank['spread']
            );
            // E a TAN publicada é a que calcula a prestação.
            $this->assertSame($def['tan'], $scenarios[$type]['tan']);
        }

        $this->assertNull($definitions['fixa']['spread'], 'a taxa fixa não tem spread');
    }

    /**
     * M-1 — cada cenário recebe o SEU prémio. Antes uma cotação única era
     * reutilizada nas quatro TAN diferentes.
     */
    public function test_the_life_premium_is_applied_per_scenario(): void
    {
        $scenarios = collect((new CreditSimulatorService)->buildScenarios(150000, null, 30, [
            'variavel_6m' => 30.10,
            'fixa' => 24.90,
        ]))->keyBy('type');

        $this->assertSame('30,10', $scenarios['variavel_6m']['banks'][0]['seguro_vida']);
        $this->assertSame('24,90', $scenarios['fixa']['banks'][0]['seguro_vida']);
        // Os cenários sem cotação ficam em branco, nunca a 0,00 €.
        $this->assertSame('', $scenarios['mista']['banks'][0]['seguro_vida']);
        $this->assertSame('', $scenarios['mista']['banks'][0]['seguro_vida_fonte']);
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

    // -------------------------------------------------------------------- TAEG

    /**
     * A3 — a TAEG é CALCULADA, e este é o exemplo trabalhado à mão que está no
     * corpo do PR. Não reimplementa o método: fixa o resultado de uma conta
     * feita fora do código.
     *
     *   Capital .............. 100.000,00 €
     *   Prazo ................ 30 anos = 360 prestações
     *   TAN .................. 4,20 % → i_TAN = 0,0035/mês
     *
     *   Prestação = 100.000 × 0,0035 / (1 − 1,0035^−360) = 489,02 €
     *
     *   Encargos incluídos (defaults):
     *     custos contratuais ......... 1.000,00 €  (inicial)
     *     Selo do crédito (0,6 %) ...... 600,00 €  (inicial)
     *     seguro de vida ............... 20,00 €/mês
     *   Encargos excluídos: DPA (custos notariais), IMT e Selo da aquisição.
     *
     *   Líquido recebido = 100.000 − 1.600 = 98.400,00 €
     *   Pagamento mensal = 489,02 + 20,00 = 509,02 €
     *
     *   Resolver 98.400 = 509,02 × [1 − (1+i)^−360] / i  →  i = 0,3898062 %/mês
     *   (verificação: 509,02 × [1 − 1,0038981^−360] / 0,0038981 = 98.400,00 ✔)
     *
     *   TAEG = (1 + 0,0038981)^12 − 1 = 4,7793 % → 4,78 %
     *
     * Confere com a intuição: a TAN efetiva anual é 4,28 %, e os 1.600 € de
     * encargos iniciais mais 20 €/mês de seguro empurram-na para 4,78 %.
     */
    public function test_taeg_matches_the_hand_worked_example(): void
    {
        $prestacao = CreditSimulatorService::annuityPayment(100000, 4.20, 360);
        $this->assertSame(489.02, $prestacao);

        $taeg = CreditSimulatorService::taeg(
            loanAmount: 100000,
            monthlyPayment: $prestacao,
            months: 360,
            upfrontCharges: 1000 + 600,
            monthlyCharges: 20.0
        );

        $this->assertSame(4.78, $taeg);
    }

    /** Sem encargos nenhuns a TAEG é a TAN convertida em taxa anual efetiva. */
    public function test_taeg_without_charges_equals_the_effective_annual_tan(): void
    {
        $prestacao = CreditSimulatorService::annuityPayment(100000, 4.20, 360);

        $this->assertSame(
            round(((1 + 0.042 / 12) ** 12 - 1) * 100, 2),
            CreditSimulatorService::taeg(100000, $prestacao, 360)
        );
    }

    public function test_taeg_grows_with_the_charges(): void
    {
        $prestacao = CreditSimulatorService::annuityPayment(150000, 3.65, 360);

        $bare = CreditSimulatorService::taeg(150000, $prestacao, 360);
        $withUpfront = CreditSimulatorService::taeg(150000, $prestacao, 360, 1900.0);
        $withEverything = CreditSimulatorService::taeg(150000, $prestacao, 360, 1900.0, 25.50);

        $this->assertGreaterThan($bare, $withUpfront);
        $this->assertGreaterThan($withUpfront, $withEverything);
    }

    public function test_taeg_is_null_when_there_is_nothing_to_solve(): void
    {
        // Prazo/prestação degenerados e um crédito sem custo nenhum: não há
        // taxa a apresentar, e a página deixa a linha de fora.
        $this->assertNull(CreditSimulatorService::taeg(100000, 0.0, 360));
        $this->assertNull(CreditSimulatorService::taeg(100000, 500.0, 0));
        $this->assertNull(CreditSimulatorService::taeg(100000, 100.0, 360));
        // Encargos iniciais maiores do que o próprio capital.
        $this->assertNull(CreditSimulatorService::taeg(1000, 50.0, 360, 2000.0));
    }

    /**
     * Que encargos entram é configurável (A3) — e mexer nos vistos muda mesmo
     * a TAEG que os cenários transportam.
     */
    public function test_the_configured_charges_change_the_scenario_taeg(): void
    {
        $this->pinFixtureConfig();

        $withDefaults = (new CreditSimulatorService)->buildScenarios(150000, 200000, 30, 25.50);

        config()->set('credit_simulator.taeg_charges', [
            'seguro_vida' => false,
            'custos_contratuais' => false,
            'dpa' => false,
            'imposto_selo_credito' => false,
            'impostos_aquisicao' => false,
        ]);
        $bare = (new CreditSimulatorService)->buildScenarios(150000, 200000, 30, 25.50);

        $this->assertGreaterThan($bare[0]['taeg'], $withDefaults[0]['taeg']);
        // Sem encargos nenhuns sobra a TAN em taxa anual efetiva.
        $this->assertSame(round(((1 + 0.0365 / 12) ** 12 - 1) * 100, 2), $bare[0]['taeg']);
    }

    /**
     * A decomposição dos impostos existe para a TAEG (a lei separa encargos do
     * crédito de custos da aquisição) e NÃO pode mudar o total que a linha
     * "Impostos de escritura" mostra.
     */
    public function test_the_tax_breakdown_still_sums_to_the_deed_taxes(): void
    {
        $parts = CreditSimulatorService::deedTaxesBreakdown(180000, 200000, 30);

        $this->assertEqualsWithDelta(
            CreditSimulatorService::deedTaxes(180000, 200000, 30),
            round(array_sum($parts), 2),
            0.005
        );
        $this->assertSame(CreditSimulatorService::imt(200000), $parts['imt']);
        $this->assertEqualsWithDelta(180000 * 0.6 / 100, $parts['selo_credito'], 0.005);
    }
}
