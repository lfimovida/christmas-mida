<?php

namespace Tests\Unit;

use App\Services\CreditSimulatorService;
use App\Services\CreditSimulatorSettings;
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
     *
     * ── PORQUE É QUE ISTO FOI REESCRITO ──────────────────────────────────
     *
     * Até aqui, as quatro asserções de total eram aritmética literal pura:
     *
     *     $this->assertSame(682.43, round(656.93 + 25.50, 2));
     *
     * Nenhuma tocava no `$bank`. Afirmavam que a calculadora do PHP sabe somar,
     * e nada mais: se o motor passasse a devolver outra prestação, a linha do
     * `assertSame('656,93', $bank['prestacao'])` ficava vermelha, mas estas
     * quatro continuavam verdes — e quem actualizasse a primeira e se
     * esquecesse destas deixava o literal 682,43 de pé dos dois lados.
     *
     * E há um agravante que explica porque é que isto durou: a metade JS desta
     * "paridade" era o tests/js/simulationMap.test.mjs, que estava fora da
     * cadeia do `npm run test:js` e NUNCA CORRIA (LF-100279). As duas metades
     * estavam ocas ao mesmo tempo — uma por tautologia, a outra por não
     * existir na execução. Por isso não havia nada que pudesse dar o alarme.
     *
     * Agora os operandos vêm todos do payload do motor. Um número que mude no
     * motor muda estes totais, e a deriva contra os literais do lado JS parte
     * aqui.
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

        // O motor NÃO cota Multirriscos e emite um branco, não um zero. É esta
        // célula que faz a biblioteca JS suprimir os totais que a incluem — o
        // simulationMap.test.mjs afirma essa supressão, e afirma os números
        // abaixo sobre a mesma coluna com o branco completado a zero. Se o
        // motor passar a emitir "0,00", os dois lados têm de mudar juntos.
        $this->assertSame('', $bank['multirriscos']);

        // Os operandos vêm do payload, não de literais reescritos. `simParseNum`
        // (resources/js/lib/simulationMap.js) faz o mesmo do outro lado.
        $num = static fn (string $v): float => (float) str_replace(',', '.', str_replace('.', '', $v));

        $prestacao = $num($bank['prestacao']);
        $seguroVida = $num($bank['seguro_vida']);
        $duracao = (int) $bank['duracao'];
        $escritura = $num($bank['outras_obrigacoes'])
            + $num($bank['custos_operacao'])
            + $num($bank['impostos_escritura']);

        // Vista Mensal: prestação + seguros (multirriscos em branco = 0 nesta
        // soma, e é por isso que o lado JS a suprime em vez de a apresentar).
        $mensal = round($prestacao + $seguroVida, 2);
        $this->assertSame(682.43, $mensal);
        // Vista Anual: ×12. Até-ao-fim: ×12×duração + custos únicos da escritura.
        $this->assertSame(8189.16, round($mensal * 12, 2));
        $this->assertSame(7742.04, round($escritura, 2));
        $this->assertSame(245674.80, round($mensal * 12 * $duracao, 2));
        $this->assertSame(253416.84, round($mensal * 12 * $duracao + $escritura, 2));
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
     *   TAEG = (1 + 0,0038981)^12 − 1 = 4,7793 % → 4,8 %
     *
     * Confere com a intuição: a TAN efetiva anual é 4,3 %, e os 1.600 € de
     * encargos iniciais mais 20 €/mês de seguro empurram-na para 4,8 %.
     *
     * M-C — o arredondamento é À DÉCIMA, e é feito uma só vez, aqui: o Anexo I
     * manda arredondar a TAEG à décima, e antes o motor arredondava a duas
     * casas e o React voltava a arredondar à décima por cima.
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

        $this->assertSame(4.8, $taeg);
    }

    /** Sem encargos nenhuns a TAEG é a TAN convertida em taxa anual efetiva. */
    public function test_taeg_without_charges_equals_the_effective_annual_tan(): void
    {
        $prestacao = CreditSimulatorService::annuityPayment(100000, 4.20, 360);

        $this->assertSame(
            round(((1 + 0.042 / 12) ** 12 - 1) * 100, 1),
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
        $this->assertSame(round(((1 + 0.0365 / 12) ** 12 - 1) * 100, 1), $bare[0]['taeg']);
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

    // ------------------------------------------------------------------- H-C
    // A TAEG da taxa MISTA corre em duas fases.

    /**
     * H-C — o defeito: a TAEG da mista era construida com a TAN do periodo
     * FIXO aplicada as 360 prestacoes, como se o crédito fosse fixo a 30 anos.
     *
     * Nos valores de referencia (150.000 EUR, 30 anos, os pressupostos do
     * fixture), isso dava 3,6% na mista contra 4,1% na variavel 6M — dois
     * créditos economicamente quase iguais a partir do 3.º ano, com meio ponto
     * percentual de diferença numa figura que a lei define para os comparar. Um
     * consumidor a saltar entre separadores era empurrado para a mista por um
     * numero que nao descrevia o crédito.
     */
    public function test_the_mixed_rate_taeg_projects_the_variable_phase(): void
    {
        $this->pinFixtureConfig();

        $mista = collect(CreditSimulatorService::scenarioDefinitions())->firstWhere('type', 'mista');
        $upfront = 1000.0 + 900.0; // custos contratuais + Selo do crédito (0,6% de 150.000)

        $oneShot = CreditSimulatorService::taeg(
            150000,
            CreditSimulatorService::annuityPayment(150000, 3.10, 360),
            360,
            $upfront,
            25.50
        );
        $twoPhase = CreditSimulatorService::taegFromPhases(
            150000,
            CreditSimulatorService::taegPaymentPhases($mista, 150000, 360),
            $upfront,
            25.50
        );

        // Os valores medidos: a correcao vale 0,4 pontos percentuais.
        $this->assertSame(3.6, $oneShot);
        $this->assertSame(4.0, $twoPhase);
    }

    /**
     * E o efeito que interessa ao consumidor: nos cenarios completos, a mista
     * deixa de aparecer meio ponto abaixo da variavel 6M, com a qual coincide
     * a partir do fim do periodo fixo. Continua abaixo — sao dois anos a 3,10%
     * em vez de 3,65% — mas por uma margem que descreve mesmo a diferenca.
     */
    public function test_the_mixed_scenario_no_longer_undercuts_the_variable_one(): void
    {
        $this->pinFixtureConfig();

        $scenarios = collect((new CreditSimulatorService)->buildScenarios(150000, 200000, 30, 25.50))
            ->keyBy('type');

        $this->assertSame(4.1, $scenarios['variavel_6m']['taeg']);
        $this->assertSame(4.0, $scenarios['mista']['taeg']);
        $this->assertLessThan(
            0.25,
            $scenarios['variavel_6m']['taeg'] - $scenarios['mista']['taeg'],
            'a mista e a variavel 6M coincidem depois do periodo fixo: a TAEG nao pode divergir meio ponto'
        );
    }

    /**
     * As fases: taxa fixa durante o periodo fixo, depois a prestacao que
     * amortiza o capital AINDA EM DIVIDA a taxa variavel corrente. A segunda
     * prestacao nao e um numero inventado — sai da anuidade do saldo restante.
     */
    public function test_the_mixed_rate_phases_amortise_the_remaining_balance(): void
    {
        $this->pinFixtureConfig();

        $mista = collect(CreditSimulatorService::scenarioDefinitions())->firstWhere('type', 'mista');
        $phases = CreditSimulatorService::taegPaymentPhases($mista, 150000, 360);

        $this->assertCount(2, $phases);
        $this->assertSame(24, $phases[0]['months']);      // 2 anos fixos
        $this->assertSame(336, $phases[1]['months']);
        $this->assertSame(640.52, $phases[0]['payment']); // anuidade a 3,10%

        $balance = CreditSimulatorService::remainingBalance(150000, 3.10, 640.52, 24);
        $this->assertSame(
            CreditSimulatorService::annuityPayment($balance, 3.65, 336),
            $phases[1]['payment']
        );
        // A prestacao sobe: a taxa variavel corrente (3,65%) e maior do que a
        // fixa inicial (3,10%). Nao e mostrada em lado nenhum — D2 — mas e o
        // que a lei manda descontar.
        $this->assertGreaterThan($phases[0]['payment'], $phases[1]['payment']);
    }

    /** Os restantes cenarios continuam a ter uma fase so. */
    public function test_single_rate_scenarios_keep_one_phase(): void
    {
        $this->pinFixtureConfig();

        foreach (['variavel_6m', 'variavel_12m', 'fixa'] as $type) {
            $def = collect(CreditSimulatorService::scenarioDefinitions())->firstWhere('type', $type);
            $phases = CreditSimulatorService::taegPaymentPhases($def, 150000, 360);

            $this->assertCount(1, $phases, "$type nao pode ter fases");
            $this->assertSame(360, $phases[0]['months']);
        }
    }

    /** Um periodo fixo maior do que o prazo volta a ser uma fase so. */
    public function test_a_fixed_period_longer_than_the_term_collapses_to_one_phase(): void
    {
        $this->pinFixtureConfig();
        config()->set('credit_simulator.rates.mista_anos_fixos', 30);

        $mista = collect(CreditSimulatorService::scenarioDefinitions())->firstWhere('type', 'mista');

        $this->assertCount(1, CreditSimulatorService::taegPaymentPhases($mista, 150000, 240));
    }

    // ------------------------------------------------------------------- M-C

    /**
     * M-C — arredondar UMA vez, a decima, no calculo.
     *
     * O Anexo I manda arredondar a TAEG a decima. O motor arredondava a duas
     * casas e o React arredondava outra vez a decima por cima; nos casos em que
     * a segunda casa empurra a primeira, o numero apresentado deixava de ser o
     * que a lei manda. Este e um deles: 4,8486% -> a lei diz 4,8%; o
     * arredondamento duplo dava 4,85% -> 4,9%.
     */
    public function test_the_taeg_is_rounded_once_to_one_decimal(): void
    {
        $taeg = CreditSimulatorService::taeg(
            loanAmount: 100000,
            monthlyPayment: CreditSimulatorService::annuityPayment(100000, 4.20, 180),
            months: 180,
            upfrontCharges: 1000.0,
            monthlyCharges: 20.0
        );

        $this->assertSame(4.8, $taeg);
        // O valor bruto e 4,8486: a decima e 4,8, e o caminho de duas casas
        // (4,85) daria 4,9. E este par que o arredondamento duplo trocava.
        $this->assertNotSame(4.9, $taeg);
    }

    /** A decima e SEMPRE a decima: nunca sai um numero com duas casas. */
    public function test_every_taeg_the_engine_publishes_has_one_decimal(): void
    {
        $this->pinFixtureConfig();

        foreach ([80000, 150000, 220000, 400000] as $loan) {
            foreach ([10, 20, 30, 40] as $years) {
                foreach ((new CreditSimulatorService)->buildScenarios($loan, $loan * 1.15, $years, 25.50) as $scenario) {
                    if ($scenario['taeg'] === null) {
                        continue;
                    }
                    $this->assertSame(
                        round($scenario['taeg'], 1),
                        $scenario['taeg'],
                        'a TAEG saiu com mais de uma casa decimal'
                    );
                }
            }
        }
    }

    // ------------------------------------------------------------------- L-B

    /**
     * L-B — a pagina promete "nunca 0%". Com TAN 0% o unico custo do crédito e
     * o cêntimo do arredondamento da prestacao, e a taxa que dai sai arredonda
     * a 0,0: isso nao e uma TAEG de zero, e a ausencia de TAEG.
     */
    public function test_a_zero_rate_credit_has_no_taeg_instead_of_zero(): void
    {
        $prestacao = CreditSimulatorService::annuityPayment(100000, 0.0, 360);

        $this->assertNull(CreditSimulatorService::taeg(100000, $prestacao, 360));
    }

    // ------------------------------------------------------------------- M-D

    /**
     * M-D — a linha da TAEG deixava de existir sem uma palavra quando os
     * encargos incluidos ultrapassavam o capital. E alcancavel a partir da
     * pagina: basta ligar "IMT e Selo da aquisicao" nos encargos e simular um
     * emprestimo pequeno sobre um imovel caro.
     */
    public function test_an_unpayable_charge_load_explains_itself_instead_of_vanishing(): void
    {
        $this->pinFixtureConfig();
        config()->set('credit_simulator.taeg_charges.impostos_aquisicao', true);

        $scenario = (new CreditSimulatorService)->buildScenarios(30000, 900000, 30, null)[0];

        $this->assertNull($scenario['taeg']);
        $this->assertNotNull($scenario['taeg_note']);
        $this->assertStringContainsString('impostos da aquisi', $scenario['taeg_note']);
    }

    /** Com TAEG, nao ha nota nenhuma a explicar a sua ausencia. */
    public function test_a_normal_scenario_carries_no_taeg_note(): void
    {
        $this->pinFixtureConfig();

        foreach ((new CreditSimulatorService)->buildScenarios(150000, 200000, 30, 25.50) as $scenario) {
            $this->assertNotNull($scenario['taeg']);
            $this->assertNull($scenario['taeg_note']);
        }
    }

    // ------------------------------------------------------------------- M-A

    /**
     * M-A — a pagina dizia "a TAEG inclui seguro de vida" a partir do visto da
     * CONFIGURACAO, enquanto a TAEG era calculada com o premio so quando havia
     * cotacao. Como a cotacao e por cenario e pode falhar nuns e nao noutros,
     * a resposta tem de ser por cenario.
     */
    public function test_the_taeg_charge_list_is_per_scenario(): void
    {
        $this->pinFixtureConfig();

        // Cotacao para dois cenarios so — exatamente o que acontece quando o
        // segurador recusa (ou tomba) a meio.
        $scenarios = collect((new CreditSimulatorService)->buildScenarios(150000, 200000, 30, [
            'variavel_6m' => 25.50,
            'variavel_12m' => 25.50,
        ]))->keyBy('type');

        $this->assertContains('seguro de vida', $scenarios['variavel_6m']['taeg_includes']);
        $this->assertNotContains(
            'seguro de vida',
            $scenarios['mista']['taeg_includes'],
            'sem premio cotado, a TAEG deste cenario nao inclui seguro de vida — e a pagina nao pode dizer que inclui'
        );
        $this->assertNotContains('seguro de vida', $scenarios['fixa']['taeg_includes']);

        // O resto da lista e o mesmo em todos: e so o seguro que depende da
        // cotacao daquele cenario.
        foreach ($scenarios as $scenario) {
            $this->assertContains('capital e juros', $scenario['taeg_includes']);
            $this->assertContains('custos contratuais', $scenario['taeg_includes']);
        }
    }

    /** Com o seguro desligado nos encargos, nenhum cenario o anuncia. */
    public function test_the_charge_list_never_announces_a_charge_that_is_switched_off(): void
    {
        $this->pinFixtureConfig();
        config()->set('credit_simulator.taeg_charges.seguro_vida', false);

        foreach ((new CreditSimulatorService)->buildScenarios(150000, 200000, 30, 25.50) as $scenario) {
            $this->assertNotContains('seguro de vida', $scenario['taeg_includes']);
        }
    }

    // ------------------------------------------------------------------- M-B

    /** `imtWith()` e o MESMO algoritmo de `imt()`, so com a tabela a variar. */
    public function test_imt_with_an_arbitrary_table_matches_the_configured_one(): void
    {
        $table = config('credit_simulator.imt_hpp_continente');

        foreach ([0, 50000, 106346, 150000, 200000, 300000, 500000, 1500000] as $value) {
            $this->assertSame(
                CreditSimulatorService::imt((float) $value),
                CreditSimulatorService::imtWith($table, (float) $value)
            );
        }
    }

    // ------------------------------------------------ LF-14: tipo de financiamento

    public function test_an_acquisition_pays_the_purchase_taxes(): void
    {
        // Aquisição (por defeito): IMT + Selo verba 1.1 sobre o valor de compra.
        $parts = CreditSimulatorService::deedTaxesBreakdown(180000, 200000, 30);

        $this->assertGreaterThan(0, $parts['imt']);
        $this->assertGreaterThan(0, $parts['selo_aquisicao']);
        $this->assertGreaterThan(0, $parts['selo_credito']);
    }

    public function test_a_transfer_pays_no_purchase_taxes_even_with_an_acquisition_value(): void
    {
        // LF-14 — numa transferência não há compra a tributar: nem IMT nem Selo
        // da aquisição, mesmo que um valor de aquisição venha preenchido. O Selo
        // do CRÉDITO mantém-se — continua a haver um crédito a escriturar.
        $parts = CreditSimulatorService::deedTaxesBreakdown(
            180000,
            200000,
            30,
            CreditSimulatorService::FINANCING_TRANSFER
        );

        $this->assertSame(0.0, $parts['imt']);
        $this->assertSame(0.0, $parts['selo_aquisicao']);
        $this->assertGreaterThan(0, $parts['selo_credito']);
    }

    public function test_the_100_percent_measure_drops_the_purchase_taxes_too(): void
    {
        // Medida 100%: mesmo tratamento da transferência (decisão LF) — fora IMT
        // e Selo da aquisição, dentro o Selo do crédito.
        $parts = CreditSimulatorService::deedTaxesBreakdown(
            200000,
            200000,
            30,
            CreditSimulatorService::FINANCING_MEASURE_100
        );

        $this->assertSame(0.0, $parts['imt']);
        $this->assertSame(0.0, $parts['selo_aquisicao']);
        $this->assertGreaterThan(0, $parts['selo_credito']);
    }

    public function test_scenarios_drop_the_deed_taxes_for_a_transfer(): void
    {
        $this->pinFixtureConfig();

        $acquisition = collect((new CreditSimulatorService)->buildScenarios(180000, 200000, 30, null))
            ->firstWhere('type', 'fixa');
        $transfer = collect((new CreditSimulatorService)->buildScenarios(
            180000,
            200000,
            30,
            null,
            CreditSimulatorService::FINANCING_TRANSFER
        ))->firstWhere('type', 'fixa');

        // Só muda o que os impostos da aquisição pesam: a transferência mostra
        // menos impostos de escritura do que a aquisição, para os mesmos inputs.
        $taxOf = fn ($sc) => (float) str_replace(['.', ','], ['', '.'], $sc['banks'][0]['impostos_escritura']);
        $this->assertLessThan($taxOf($acquisition), $taxOf($transfer));
    }

    // ------------------------------------------------ LF-14: taxa de esforço

    public function test_the_effort_rate_is_absent_without_income(): void
    {
        // Sem rendimento (o caso do simulador público) não há taxa de esforço.
        foreach ((new CreditSimulatorService)->buildScenarios(150000, 200000, 30, null) as $scenario) {
            $this->assertNull($scenario['taxa_esforco']);
            $this->assertFalse($scenario['taxa_esforco_excede']);
        }
    }

    public function test_the_effort_rate_is_the_payment_over_income(): void
    {
        config()->set('credit_simulator.max_effort_rate_pct', 45);

        $scenario = collect((new CreditSimulatorService)->buildScenarios(
            150000,
            200000,
            30,
            null,
            CreditSimulatorService::FINANCING_ACQUISITION,
            2000.0
        ))->firstWhere('type', 'fixa');

        $expected = round($scenario['prestacao'] / 2000.0 * 100, 1);
        $this->assertSame($expected, $scenario['taxa_esforco']);
    }

    public function test_the_effort_rate_flags_when_it_exceeds_the_limit(): void
    {
        config()->set('credit_simulator.max_effort_rate_pct', 45);

        // Rendimento baixo para o capital → prestação muito acima de 45%.
        $scenario = collect((new CreditSimulatorService)->buildScenarios(
            200000,
            250000,
            30,
            null,
            CreditSimulatorService::FINANCING_ACQUISITION,
            800.0
        ))->firstWhere('type', 'fixa');

        $this->assertGreaterThan(45, $scenario['taxa_esforco']);
        $this->assertTrue($scenario['taxa_esforco_excede']);
        $this->assertSame(45.0, $scenario['taxa_esforco_limite']);
    }

    public function test_a_comfortable_effort_rate_is_not_flagged(): void
    {
        config()->set('credit_simulator.max_effort_rate_pct', 45);

        // Rendimento folgado → esforço bem abaixo do limite.
        $scenario = collect((new CreditSimulatorService)->buildScenarios(
            150000,
            200000,
            30,
            null,
            CreditSimulatorService::FINANCING_ACQUISITION,
            6000.0
        ))->firstWhere('type', 'fixa');

        $this->assertLessThan(45, $scenario['taxa_esforco']);
        $this->assertFalse($scenario['taxa_esforco_excede']);
    }

    // ------------------------------------------------ LF-14: prazo pela idade

    public function test_the_max_term_comes_from_the_oldest_borrower(): void
    {
        // Alguém com 50 anos: 75 − 50 = 25 anos de prazo máximo.
        $birth50 = now()->subYears(50)->format('Y-m-d');
        $this->assertSame(25, CreditSimulatorService::maxTermYearsByAge([$birth50], 75, 40));

        // Com dois titulares manda o mais velho (55) → 75 − 55 = 20.
        $birth40 = now()->subYears(40)->format('Y-m-d');
        $birth55 = now()->subYears(55)->format('Y-m-d');
        $this->assertSame(20, CreditSimulatorService::maxTermYearsByAge([$birth40, $birth55], 75, 40));
    }

    public function test_the_max_term_is_capped_by_the_insurer_ceiling(): void
    {
        // Alguém com 25 anos daria 50 pela idade, mas o teto do segurador (40)
        // manda: nunca se propõe mais do que o segurador aceita.
        $birth25 = now()->subYears(25)->format('Y-m-d');
        $this->assertSame(40, CreditSimulatorService::maxTermYearsByAge([$birth25], 75, 40));
    }

    public function test_no_birth_date_leaves_the_age_limit_out(): void
    {
        // Sem datas, o limite de idade não se aplica: devolve o teto recebido.
        $this->assertSame(40, CreditSimulatorService::maxTermYearsByAge([null, null], 75, 40));
        $this->assertSame(40, CreditSimulatorService::maxTermYearsByAge([''], 75, 40));
    }

    public function test_a_borrower_at_the_age_limit_has_no_term_left(): void
    {
        $birth76 = now()->subYears(76)->format('Y-m-d');
        $this->assertSame(0, CreditSimulatorService::maxTermYearsByAge([$birth76], 75, 40));
    }

    // ------------------------------- LF-100235: os limites da regra da idade

    public function test_the_client_example_holds_with_the_real_insurer_ceiling(): void
    {
        // O caso do feedback, com o teto REAL do segurador (57) e não um teto
        // de teste: «eu que tenho 50 anos não posso fazer um crédito com a
        // vigência do contrato de mais 40 anos». 75 − 50 = 25.
        $ceiling = \App\Services\Insurance\RealVidaHabitacaoSimulator::MAX_TERM_YEARS;
        $birth50 = now()->subYears(50)->format('Y-m-d');

        $this->assertSame(25, CreditSimulatorService::maxTermYearsByAge([$birth50], 75, $ceiling));
        $this->assertLessThan(40, CreditSimulatorService::maxTermYearsByAge([$birth50], 75, $ceiling));
    }

    public function test_the_age_limit_is_exact_on_the_birthday_and_the_day_before(): void
    {
        // Anos COMPLETOS: quem faz 50 hoje tem 25; quem os faz amanhã tem 49 e
        // ainda apanha 26. Um erro de um ano aqui é um ano de crédito.
        $today50 = now()->subYears(50)->format('Y-m-d');
        $tomorrow50 = now()->subYears(50)->addDay()->format('Y-m-d');

        $this->assertSame(25, CreditSimulatorService::maxTermYearsByAge([$today50], 75, 57));
        $this->assertSame(26, CreditSimulatorService::maxTermYearsByAge([$tomorrow50], 75, 57));
    }

    public function test_exactly_at_the_limit_age_leaves_zero(): void
    {
        // 75 em ponto → 0 (não 1, nem negativo); 74 → 1.
        $birth75 = now()->subYears(75)->format('Y-m-d');
        $birth74 = now()->subYears(74)->format('Y-m-d');

        $this->assertSame(0, CreditSimulatorService::maxTermYearsByAge([$birth75], 75, 57));
        $this->assertSame(1, CreditSimulatorService::maxTermYearsByAge([$birth74], 75, 57));
    }

    public function test_only_one_of_two_holders_has_a_date(): void
    {
        // A data em falta é ignorada, mas a que existe manda: dois titulares em
        // que só um tem data dão o mesmo que esse sozinho — nunca "sem limite".
        $birth60 = now()->subYears(60)->format('Y-m-d');

        $this->assertSame(15, CreditSimulatorService::maxTermYearsByAge([$birth60, null], 75, 57));
        $this->assertSame(15, CreditSimulatorService::maxTermYearsByAge([null, $birth60], 75, 57));
        $this->assertSame(15, CreditSimulatorService::maxTermYearsByAge([$birth60, ''], 75, 57));
    }

    public function test_an_unreadable_date_is_ignored_but_a_readable_one_still_rules(): void
    {
        // Lixo no campo não pode APAGAR o limite quando há outra data boa.
        $birth60 = now()->subYears(60)->format('Y-m-d');

        $this->assertSame(57, CreditSimulatorService::maxTermYearsByAge(['não-é-uma-data'], 75, 57));
        $this->assertSame(15, CreditSimulatorService::maxTermYearsByAge(['xpto', $birth60], 75, 57));
    }

    public function test_a_future_birth_date_does_not_lift_the_limit(): void
    {
        // LF-100235 — o diffInYears do Carbon 3 é COM SINAL: uma data futura
        // dava uma idade negativa e 75 − (−5) = 80 ALARGAVA o prazo máximo para
        // lá do limite. Uma data futura trata-se como ilegível.
        //
        // REVISÃO #348 (mutação M7): com o teto do segurador (57) à frente, este
        // teste passava IDENTICAMENTE com e sem a guarda — 75 − (idade negativa)
        // excede sempre 57, e o teto tapava tudo. A guarda estava certa e
        // inobservável: apagá-la deixava 58 unitários e 16 de feature verdes.
        //
        // É preciso um teto ALTO para a ver. Com 200, a guarda devolve 200 (a
        // data não conta, o limite de idade não se aplica) e sem ela devolve
        // 79 (= 75 + 4, a idade negativa a ALARGAR o prazo). Esta é a asserção
        // que fica vermelha quando alguém apaga o `if ($age < 0) continue;`.
        $future = now()->addYears(5)->format('Y-m-d');
        $birth60 = now()->subYears(60)->format('Y-m-d');

        $this->assertSame(
            200,
            CreditSimulatorService::maxTermYearsByAge([$future], 75, 200),
            'sem a guarda da idade negativa isto dá 79: a data futura ALARGA o prazo máximo'
        );

        $this->assertSame(57, CreditSimulatorService::maxTermYearsByAge([$future], 75, 57));
        $this->assertSame(15, CreditSimulatorService::maxTermYearsByAge([$future, $birth60], 75, 57));
    }

    /**
     * REVISÃO #348, nota à margem do F3: uma data futura a MENOS de um ano dá
     * `(int) -0.49 = 0` e não entra na guarda — conta como recém-nascido. É
     * inofensivo (o `max()` nunca a escolhe, e sozinha o limite fica no teto na
     * mesma), mas a afirmação «data futura é tratada como ilegível» só é
     * verdadeira a partir de um ano. Fica escrito no teste, para não voltar a
     * ser descoberto.
     */
    public function test_a_birth_date_less_than_a_year_in_the_future_reads_as_a_newborn(): void
    {
        $soon = now()->addMonths(6)->format('Y-m-d');
        $birth60 = now()->subYears(60)->format('Y-m-d');

        // Idade 0 → 75 − 0 = 75, cortado pelo teto. Não ALARGA nada.
        $this->assertSame(57, CreditSimulatorService::maxTermYearsByAge([$soon], 75, 57));
        $this->assertSame(75, CreditSimulatorService::maxTermYearsByAge([$soon], 75, 200));
        // E ao lado de uma data boa continua a mandar o mais velho.
        $this->assertSame(15, CreditSimulatorService::maxTermYearsByAge([$soon, $birth60], 75, 57));
    }

    /**
     * LF-100235 — `oldestAgeOf` é o que a MENSAGEM usa, e o que a mensagem
     * precisa é da idade em bruto: `maxTermYearsByAge` corta em 0 e a frase
     * dizia «sobrariam 0 anos» a quem tem 76 (sobram −1).
     */
    public function test_the_oldest_age_is_read_without_the_zero_floor(): void
    {
        $this->assertSame(76, CreditSimulatorService::oldestAgeOf([now()->subYears(76)->format('Y-m-d')]));
        $this->assertSame(
            60,
            CreditSimulatorService::oldestAgeOf([
                now()->subYears(40)->format('Y-m-d'),
                now()->subYears(60)->format('Y-m-d'),
            ])
        );
        $this->assertNull(CreditSimulatorService::oldestAgeOf([null, '', 'xpto']));
        $this->assertNull(CreditSimulatorService::oldestAgeOf([now()->addYears(5)->format('Y-m-d')]));
    }

    /**
     * REVISÃO #348 — um rendimento de 0,01 € dava uma taxa de esforço de
     * 9 156 700%, escrita tal e qual. O número está certo e não informa
     * ninguém: lê-se como uma avaria do simulador.
     */
    public function test_an_absurd_effort_rate_is_written_as_a_ceiling(): void
    {
        $this->assertSame('> 1.000%', CreditSimulatorService::effortRateLabel(9156700.0));
        $this->assertSame('> 1.000%', CreditSimulatorService::effortRateLabel(1000.0));
        $this->assertSame('999,9%', CreditSimulatorService::effortRateLabel(999.9));
        $this->assertSame('45,0%', CreditSimulatorService::effortRateLabel(45.0));
        $this->assertSame('22,9%', CreditSimulatorService::effortRateLabel(22.85));
        $this->assertNull(CreditSimulatorService::effortRateLabel(null));
    }

    /**
     * REVISÃO #348 — numa transferência (ou medida 100%) o IMT e o Selo da
     * aquisição vêm a ZERO do breakdown e não entram na TAEG; a FRASE
     * continuava a anunciá-los. Mesmo remédio do M-A para o seguro de vida.
     */
    public function test_the_taeg_note_does_not_announce_purchase_taxes_that_did_not_enter(): void
    {
        $charges = [
            'seguro_vida' => false,
            'custos_contratuais' => false,
            'dpa' => false,
            'imposto_selo_credito' => true,
            'impostos_aquisicao' => true,
        ];

        $this->assertContains(
            'IMT e Selo da aquisição',
            CreditSimulatorSettings::taegChargeLabels(null, true, $charges)
        );
        $this->assertNotContains(
            'IMT e Selo da aquisição',
            CreditSimulatorSettings::taegChargeLabels(null, false, $charges)
        );
        // Sem a resposta explícita (null) a lista descreve só a configuração,
        // como antes — é o que a página de definições continua a fazer.
        $this->assertContains(
            'IMT e Selo da aquisição',
            CreditSimulatorSettings::taegChargeLabels(null, null, $charges)
        );
        // E o Selo do CRÉDITO, que é devido nos três tipos, não é apanhado no
        // mesmo laço.
        $this->assertContains(
            'Imposto do Selo do crédito',
            CreditSimulatorSettings::taegChargeLabels(null, false, $charges)
        );
    }

    /**
     * LF-100235 — a regra da idade, contra o ficheiro que o JS também lê.
     *
     * A revisão do #348: «a aritmética não está num sítio, está em dois, e nada
     * no conjunto de testes obriga as duas a concordar — são duas suites
     * independentes a afirmar os mesmos números à mão». Passa a haver um
     * ficheiro só (tests/fixtures/credit_term_by_age_cases.json) que os dois
     * lados leem: mudar a regra aqui e não em resources/js/lib/creditTermByAge.js
     * parte o teste do outro lado. É o que torna barata a margem que a pergunta
     * 2 da L&F levanta («a idade conta-se à data da simulação»).
     *
     * As idades vêm em anos e a data é construída com o relógio DESTE lado
     * (Europe/Lisbon); o JS constrói a dele com a hora local do browser. É essa
     * diferença que o teste atravessa.
     */
    public function test_the_age_rule_matches_the_cases_the_js_side_also_asserts(): void
    {
        $spec = json_decode(
            file_get_contents(base_path('tests/fixtures/credit_term_by_age_cases.json')),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        $this->assertNotEmpty($spec['cases']);

        foreach ($spec['cases'] as $case) {
            $birthDates = array_map(
                fn (int $age) => now()->subYears($age)->format('Y-m-d'),
                $case['ages']
            );

            $this->assertSame(
                $case['effectiveMaxTerm'],
                CreditSimulatorService::maxTermYearsByAge(
                    $birthDates,
                    $spec['maxAgeAtPayoff'],
                    $spec['ceiling']
                ),
                $case['nome']
            );

            // `maxTermByAge` é o limite ANTES do teto do segurador: null quando
            // não há data legível nenhuma.
            $oldest = CreditSimulatorService::oldestAgeOf($birthDates);
            $this->assertSame(
                $case['maxTermByAge'],
                $oldest === null ? null : max(0, $spec['maxAgeAtPayoff'] - $oldest),
                $case['nome'].' (limite pela idade, sem o teto)'
            );

            // A DECISÃO, não uma cópia da conta escrita aqui: esta asserção
            // corria antes sobre `$case['effectiveMaxTerm'] < $spec['floor']`,
            // que é o ficheiro a comparar-se a si mesmo — partir a regra
            // verdadeira no controlador deixava este teste VERDE. Agora chama a
            // função que a validação também chama.
            $this->assertSame(
                $case['impossible'],
                CreditSimulatorService::ageMakesSimulationImpossible(
                    CreditSimulatorService::maxTermYearsByAge(
                        $birthDates,
                        $spec['maxAgeAtPayoff'],
                        $spec['ceiling']
                    ),
                    $spec['floor']
                ),
                $case['nome'].' (abaixo do piso do crédito à habitação?)'
            );
        }
    }

    /** LF-100235 — os rótulos dos tipos de financiamento, numa só definição. */
    public function test_the_financing_type_labels_have_one_definition(): void
    {
        $this->assertSame('Aquisição', CreditSimulatorService::financingTypeLabel(null));
        $this->assertSame('Aquisição', CreditSimulatorService::financingTypeLabel('aquisicao'));
        $this->assertSame('Transferência (mudança de banco)', CreditSimulatorService::financingTypeLabel('transferencia'));
        $this->assertSame('Medida 100%', CreditSimulatorService::financingTypeLabel('medida_100'));

        $this->assertSame(
            CreditSimulatorService::financingTypes(),
            array_column(CreditSimulatorService::financingTypeOptions(), 'value'),
            'a lista que o frontend recebe e a lista que a validação aceita têm de ser a mesma'
        );
    }

    public function test_the_limit_never_goes_below_zero_or_above_the_ceiling(): void
    {
        $birth120 = now()->subYears(120)->format('Y-m-d');
        $birth18 = now()->subYears(18)->format('Y-m-d');

        $this->assertSame(0, CreditSimulatorService::maxTermYearsByAge([$birth120], 75, 57));
        $this->assertSame(57, CreditSimulatorService::maxTermYearsByAge([$birth18], 75, 57));
    }
}
