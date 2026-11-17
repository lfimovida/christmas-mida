<?php

namespace Tests\Feature;

use App\Http\Controllers\ProcessManagementController;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\CreditSimulatorService;
use App\Services\CreditSimulatorSettings;
use App\Services\Mida\MidaToolRegistry;
use App\Services\SimulationMapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1163 — a célula «Impostos de escritura (IMT + Selo)» de cada coluna do
 * Mapa de Simulações calcula-se a partir do Valor de Aquisição, do Valor do
 * empréstimo e da Duração dessa coluna, com a MESMA implementação do simulador
 * de crédito público (deedTaxesBreakdown + a tabela em vigor em Administração
 * → Simulador de Crédito), e a Mida responde com a mesma conta.
 *
 * A tabela é fixada em setUp(): estes testes provam a conta e o caminho, não os
 * escalões de 2026 (que a L&F ainda valida). Valores à mão:
 *   aquisição 250 000 € → escalão 7 % com parcela a abater 10 457,96 €
 *     IMT = 17 500,00 − 10 457,96 = 7 042,04 €
 *   Selo aquisição 0,8 % × 250 000 = 2 000,00 €
 *   Selo crédito   0,6 % × 200 000 = 1 200,00 € (prazo ≥ 5 anos)
 *   total = 10 242,04 €
 */
class SimMapDeedTaxesTest extends TestCase
{
    use RefreshDatabase;

    private User $cm;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->cm = User::factory()->create();
        $this->cm->assignRole('CreditManager');

        CreditSimulatorSettings::put([
            'imt_hpp_continente' => [
                ['limit' => 106346.0, 'rate' => 0.0, 'abate' => 0.0],
                ['limit' => 145470.0, 'rate' => 2.0, 'abate' => 2126.92],
                ['limit' => 198347.0, 'rate' => 5.0, 'abate' => 6491.02],
                ['limit' => 330539.0, 'rate' => 7.0, 'abate' => 10457.96],
                ['limit' => 660982.0, 'rate' => 8.0, 'abate' => 13763.35],
                ['limit' => 1150853.0, 'rate' => 6.0, 'abate' => null],
                ['limit' => null, 'rate' => 7.5, 'abate' => null],
            ],
            'selo' => [
                'aquisicao_pct' => 0.8,
                'credito_pct_ate_5_anos' => 0.5,
                'credito_pct_5_ou_mais_anos' => 0.6,
            ],
        ], null, 'LF-1163 teste');
    }

    private function makeProcess(string $financingType = 'Nova Aquisição'): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->cm->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);
        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => $financingType,
            'requested_capital' => 200000,
        ]);
        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'João Silva', 'email' => 'joao@teste.pt',
            'phone_number' => '912345678', 'first_holder' => true,
        ])->save();

        return $proposal->fresh();
    }

    private function quote(Proposal $p, array $cells)
    {
        return $this->actingAs($this->cm)->postJson(route('process.deed-taxes', ['id' => $p->id]), $cells);
    }

    public function test_a_column_gets_imt_plus_both_stamp_duties_from_its_own_values(): void
    {
        $this->quote($this->makeProcess(), [
            'valor_aquisicao' => '250.000,00€',
            'loan_amount' => '200.000,00€',
            'duracao' => '30',
        ])->assertOk()->assertJson([
            'success' => true,
            'imt' => 7042.04,
            'selo_aquisicao' => 2000.0,
            'selo_credito' => 1200.0,
            'total' => 10242.04,
            'value' => '10242,04€',
            'source' => CreditSimulatorService::DEED_TAXES_SOURCE,
        ]);
    }

    /** Francisco, 08/09: a CGD dá 210k, o BPI 300k — o Selo do crédito muda com isso. */
    public function test_two_banks_approving_different_loans_get_different_taxes(): void
    {
        $p = $this->makeProcess();
        $cgd = $this->quote($p, ['valor_aquisicao' => '350000', 'loan_amount' => '210000', 'duracao' => '30'])->assertOk();
        $bpi = $this->quote($p, ['valor_aquisicao' => '350000', 'loan_amount' => '300000', 'duracao' => '30'])->assertOk();

        // 350 000 → 8 % − 13 763,35 = 14 236,65; Selo aquisição 2 800,00.
        $this->assertSame(14236.65, $cgd->json('imt'));
        $this->assertSame(1260.0, (float) $cgd->json('selo_credito'));
        $this->assertSame(1800.0, (float) $bpi->json('selo_credito'));
        $this->assertSame(18296.65, $cgd->json('total'));
        $this->assertSame(18836.65, $bpi->json('total'));
    }

    public function test_a_transfer_pays_only_the_stamp_duty_on_the_loan(): void
    {
        $this->quote($this->makeProcess('Transferência'), [
            'valor_aquisicao' => '250000',
            'loan_amount' => '150000',
            'duracao' => '25',
        ])->assertOk()->assertJson(['imt' => 0, 'selo_aquisicao' => 0, 'selo_credito' => 900.0, 'total' => 900.0]);
    }

    /**
     * André, 23/10: o «Financiamento a 100%» do processo é a «Medida 100%» do
     * simulador (LF-14) — sem IMT nem Selo da aquisição, com o Selo do crédito.
     */
    public function test_financing_at_100_percent_gets_the_simulators_medida_100_taxes(): void
    {
        $response = $this->quote($this->makeProcess('Financiamento a 100%'), [
            'valor_aquisicao' => '250.000,00€',
            'loan_amount' => '250.000,00€',
            'duracao' => '30',
        ])->assertOk()->assertJson([
            'success' => true,
            'imt' => 0,
            'selo_aquisicao' => 0,
            'selo_credito' => 1500.0,
            'total' => 1500.0,
        ]);

        $simulator = CreditSimulatorService::deedTaxesBreakdown(250000.0, 250000.0, 30, CreditSimulatorService::FINANCING_MEASURE_100);
        $this->assertSame(round($simulator['imt'], 2), (float) $response->json('imt'));
        $this->assertSame(round($simulator['selo_aquisicao'], 2), (float) $response->json('selo_aquisicao'));
        $this->assertSame(round($simulator['selo_credito'], 2), (float) $response->json('selo_credito'));
        $this->assertSame(
            CreditSimulatorService::deedTaxes(250000.0, 250000.0, 30, CreditSimulatorService::FINANCING_MEASURE_100),
            (float) $response->json('total')
        );
        $this->assertSame(CreditSimulatorService::FINANCING_MEASURE_100, ProcessManagementController::deedTaxFinancingType('Financiamento a 100%'));
    }

    /** André, 23/10: num Crédito Pessoal não há escritura — nem IMT nem Selo da aquisição. */
    public function test_a_personal_credit_gets_no_deed_taxes_even_with_an_acquisition_value(): void
    {
        $response = $this->quote($this->makeProcess('Crédito Pessoal'), [
            'valor_aquisicao' => '250000',
            'loan_amount' => '20000',
            'duracao' => '7',
        ])->assertStatus(422)->assertJson(['success' => false, 'no_deed' => true]);

        $this->assertNull($response->json('imt'));
        $this->assertNull($response->json('selo_aquisicao'));
        $this->assertNull($response->json('value'));
        $this->assertNull(ProcessManagementController::deedTaxFinancingType('Crédito Pessoal'));
        $this->assertSame(CreditSimulatorService::FINANCING_ACQUISITION, ProcessManagementController::deedTaxFinancingType('Nova Aquisição'));
        $this->assertSame(CreditSimulatorService::FINANCING_TRANSFER, ProcessManagementController::deedTaxFinancingType('Transferência BBVA'));
    }

    /** André, 23/10: o Crédito ao Consumo (Empresarial) também não tem imóvel — mesma regra. */
    public function test_a_consumer_credit_gets_no_deed_taxes_even_with_an_acquisition_value(): void
    {
        $response = $this->quote($this->makeProcess('Crédito ao Consumo'), [
            'valor_aquisicao' => '250000',
            'loan_amount' => '30000',
            'duracao' => '6',
        ])->assertStatus(422)->assertJson(['success' => false, 'no_deed' => true]);

        $this->assertNull($response->json('imt'));
        $this->assertNull($response->json('selo_aquisicao'));
        $this->assertStringContainsString('Crédito ao Consumo (Empresarial)', $response->json('message'));
        $this->assertNull(ProcessManagementController::deedTaxFinancingType('Crédito ao Consumo'));
        foreach (\App\Support\FinancingType::WITHOUT_PROPERTY as $type) {
            $this->assertNull(ProcessManagementController::deedTaxFinancingType($type), $type);
        }
        $this->assertStringContainsString(
            json_encode(\App\Support\FinancingType::WITHOUT_PROPERTY, JSON_UNESCAPED_UNICODE),
            str_replace(', ', ',', file_get_contents(base_path('resources/js/lib/simulationMap.js'))),
            'SIM_NO_DEED_FINANCING_TYPES tem de ser a mesma lista que FinancingType::WITHOUT_PROPERTY'
        );
        // O Crédito Empresarial é hipotecário: há imóvel, continua a calcular.
        $this->assertSame(CreditSimulatorService::FINANCING_ACQUISITION, ProcessManagementController::deedTaxFinancingType('Crédito Empresarial'));
    }

    public function test_a_loan_shorter_than_five_years_uses_the_short_term_rate(): void
    {
        $this->quote($this->makeProcess(), [
            'valor_aquisicao' => '',
            'loan_amount' => '100000',
            'duracao' => '4',
        ])->assertOk()->assertJson(['imt' => 0, 'selo_aquisicao' => 0, 'selo_credito' => 500.0, 'total' => 500.0]);
    }

    /** Revisão LF-1163: «48 meses» são 4 anos (taxa curta), «48 anos» não. */
    public function test_the_duration_unit_in_the_cell_is_honoured(): void
    {
        $p = $this->makeProcess();
        $this->quote($p, ['valor_aquisicao' => '', 'loan_amount' => '100000', 'duracao' => '48 meses'])
            ->assertOk()->assertJson(['selo_credito' => 500.0, 'total' => 500.0]);
        $this->quote($p, ['valor_aquisicao' => '', 'loan_amount' => '100000', 'duracao' => '48 anos'])
            ->assertOk()->assertJson(['selo_credito' => 600.0, 'total' => 600.0]);
    }

    public function test_without_loan_or_duration_it_refuses_with_a_readable_reason(): void
    {
        $p = $this->makeProcess();
        $this->quote($p, ['valor_aquisicao' => '250000', 'loan_amount' => '0', 'duracao' => '30'])
            ->assertStatus(422)->assertJson(['success' => false]);
        $this->quote($p, ['valor_aquisicao' => '250000', 'loan_amount' => '200000', 'duracao' => 'abc'])
            ->assertStatus(422)->assertJson(['success' => false]);

        // #697 validation (F3): «calcular» on a column whose Duração or Valor do
        // empréstimo is still empty (what the editor sends) gets the readable
        // reason, never «O campo "duracao" é obrigatório.» / «"loan amount"».
        $readable = 'Para calcular os impostos a coluna precisa do Valor do empréstimo e da Duração.';
        foreach ([
            ['valor_aquisicao' => '250000', 'loan_amount' => '200000', 'duracao' => ''],
            ['valor_aquisicao' => '250000', 'loan_amount' => '', 'duracao' => '30'],
            ['valor_aquisicao' => '', 'loan_amount' => '', 'duracao' => ''],
            ['valor_aquisicao' => '250000'],
        ] as $cells) {
            $this->quote($p, $cells)
                ->assertStatus(422)
                ->assertExactJson(['success' => false, 'message' => $readable]);
        }
    }

    /** O mesmo número que o simulador público dá para os mesmos dados. */
    public function test_the_map_and_the_public_simulator_share_one_implementation(): void
    {
        $response = $this->quote($this->makeProcess(), [
            'valor_aquisicao' => '180000', 'loan_amount' => '160000', 'duracao' => '35',
        ])->assertOk();

        $this->assertSame(
            CreditSimulatorService::deedTaxes(160000.0, 180000.0, 35),
            (float) $response->json('total')
        );
    }

    public function test_the_calculated_provenance_is_saved_and_read_back(): void
    {
        $p = $this->makeProcess();
        $bank = fn (string $name, string $tax, string $source) => [
            'name' => $name,
            'loan_amount' => '200000',
            'expenses' => [
                'valorAquisicao' => '250000', 'valorEmprestimo' => '200000',
                'prestacao' => '', 'duracao' => '30',
                'seguroVida' => '', 'seguroVidaFonte' => '', 'multirriscos' => '',
                'outrasObrigacoes' => '', 'custosOperacao' => '',
                'impostosEscritura' => $tax, 'impostosEscrituraProprio' => '',
                'impostosEscrituraFonte' => $source,
                'despesasTotais' => '',
            ],
            'rates' => ['spread' => '', 'euribor' => '', 'estruturaTaxa' => ''],
        ];

        $this->actingAs($this->cm)->postJson(route('process.update-simulation-map', ['id' => $p->id]), [
            'scenarios' => [['name' => 'Cenário 1', 'type' => null, 'banks' => [
                $bank('CGD', '10242,04€', CreditSimulatorService::DEED_TAXES_SOURCE),
                $bank('BPI', '9000,00€', ''),
            ]]],
        ])->assertSuccessful();

        $rows = FundingSimulationMap::where('proposal_id', $p->id)->get()->keyBy('bank_name');
        $this->assertSame('calculado_lf', $rows['CGD']->impostos_escritura_fonte);
        $this->assertNull($rows['BPI']->impostos_escritura_fonte);

        $banks = collect(SimulationMapService::scenariosFor($p)[0]['banks'])->keyBy('bank_name');
        $this->assertSame('calculado_lf', $banks['CGD']['impostos_escritura_fonte']);
        $this->assertSame('10242,04€', $banks['CGD']['impostos_escritura']);
    }

    /**
     * #697 validation (F2): a calculated cell was worked out for the process's
     * type at the time. When the GC changes the type (here, a purchase that
     * turns out to be a Crédito Pessoal), the purchase IMT must not stay on the
     * map under «sem escritura», counted in the totals. A hand-written value
     * stays; saving the same type again clears nothing.
     */
    public function test_changing_the_financing_type_clears_only_the_calculated_deed_taxes(): void
    {
        $p = $this->makeProcess('Nova Aquisição');
        $bank = fn (string $name, string $tax, string $source) => [
            'name' => $name,
            'loan_amount' => '200000',
            'expenses' => [
                'valorAquisicao' => '250000', 'valorEmprestimo' => '200000',
                'prestacao' => '850,00€', 'duracao' => '30',
                'seguroVida' => '', 'seguroVidaFonte' => '', 'multirriscos' => '',
                'outrasObrigacoes' => '', 'custosOperacao' => '',
                'impostosEscritura' => $tax, 'impostosEscrituraProprio' => '',
                'impostosEscrituraFonte' => $source,
                'despesasTotais' => '',
            ],
            'rates' => ['spread' => '', 'euribor' => '', 'estruturaTaxa' => ''],
        ];
        $this->actingAs($this->cm)->postJson(route('process.update-simulation-map', ['id' => $p->id]), [
            'scenarios' => [['name' => 'Cenário 1', 'type' => null, 'banks' => [
                $bank('CGD', '10242,04€', CreditSimulatorService::DEED_TAXES_SOURCE),
                $bank('BPI', '9000,00€', ''),
            ]]],
        ])->assertSuccessful();

        $save = fn (string $type) => $this->actingAs($this->cm)->patch(
            route('process.update-funding-details', ['id' => $p->id]),
            ['financing_type' => $type, 'loan_capital' => 200000, 'notes' => null]
        )->assertSessionHasNoErrors();

        // Same type again (the card re-sends it on every save): nothing changes.
        $save('Nova Aquisição');
        $rows = FundingSimulationMap::where('proposal_id', $p->id)->get()->keyBy('bank_name');
        $this->assertSame('10242,04€', $rows['CGD']->impostos_escritura);

        $save('Crédito Pessoal');
        $rows = FundingSimulationMap::where('proposal_id', $p->id)->get()->keyBy('bank_name');
        $this->assertNull($rows['CGD']->impostos_escritura, 'the purchase taxes calculated for the old type are gone');
        $this->assertNull($rows['CGD']->impostos_escritura_fonte);
        $this->assertSame('9000,00€', $rows['BPI']->impostos_escritura, 'a hand-written value stays');
        $this->assertSame('850,00€', $rows['CGD']->prestacao, 'the rest of the column stays');
    }

    /**
     * Um IMT + Selo calculado deriva dos valores herdados do processo: não faz
     * de um separador sem oferta um separador preenchido (nem de uma coluna
     * vazia uma opção para o cliente). Escrito à mão, conta como sempre contou.
     */
    public function test_a_calculated_tax_alone_does_not_make_a_scenario_filled(): void
    {
        $calculated = ['banks' => [[
            'bank_name' => 'CGD', 'valor_aquisicao' => '250000', 'loan_amount' => '200000',
            'impostos_escritura' => '10242,04€', 'impostos_escritura_fonte' => 'calculado_lf',
        ]]];
        $this->assertFalse(SimulationMapService::scenarioIsFilled($calculated));
        $this->assertFalse(SimulationMapService::scenarioHasAnyValue($calculated));
        $this->assertFalse(SimulationMapService::bankColumnHasValue($calculated['banks'][0]));

        $manual = $calculated;
        $manual['banks'][0]['impostos_escritura_fonte'] = null;
        $this->assertTrue(SimulationMapService::scenarioIsFilled($manual));
        $this->assertTrue(SimulationMapService::scenarioHasAnyValue($manual));
        $this->assertTrue(SimulationMapService::bankColumnHasValue($manual['banks'][0]));
    }

    public function test_mida_answers_with_the_same_formula_and_says_what_it_assumed(): void
    {
        $result = app(MidaToolRegistry::class)->execute('calculate_deed_taxes', [
            'acquisition_value' => 250000,
            'loan_amount' => 200000,
            'term_years' => 30,
        ], $this->cm);

        $this->assertTrue($result['ok']);
        $data = json_decode($result['content'], true);
        $this->assertSame(10242.04, $data['total_impostos']);
        $this->assertSame(7042.04, $data['imt']);
        $this->assertContains('IMT de habitação própria e permanente, Continente (2.ª habitação, IMT Jovem e regiões autónomas não considerados).', $data['pressupostos']);
        $this->assertTrue($data['estimativa']);
    }
}
