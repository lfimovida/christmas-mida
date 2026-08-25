<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BankContact;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\SimulationMapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package C — the five rate scenarios of the Mapa de Simulações (LF-343), the
 * "how many scenarios are actually filled" rule the PDF uses (LF-1090) and the
 * FINE↔bank matching that decides what the client sees (LF-1092).
 */
class SimulationMapScenariosTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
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
            'creator_id' => $this->creditManager->id,
            'stage' => 'Simulação banco',
            'priority' => 'media',
            'number' => 'TST-' . uniqid(),
        ]);

        FundingProposal::create([
            'proposal_id' => $proposal->id,
            'financing_type' => $financingType,
            'requested_capital' => 160000,
        ]);

        return $proposal->fresh();
    }

    /** One scenario per rate type, saved and read back with its type. */
    public function test_the_map_saves_the_five_named_rate_scenarios(): void
    {
        $proposal = $this->makeProcess();

        $types = ['variavel_6m', 'variavel_12m', 'mista', 'fixa', 'outros'];
        $scenarios = array_map(fn ($type) => [
            'name' => null,
            'type' => $type,
            'banks' => [[
                'name' => 'CGD',
                'loan_amount' => '160000,00€',
                'expenses' => ['prestacao' => '683,20€', 'duracao' => '30'],
                'rates' => ['spread' => '0,85%', 'euribor' => '3,1%', 'estruturaTaxa' => 'Euribor 6M + spread 0,85%'],
            ]],
        ], $types);

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-simulation-map', ['id' => $proposal->id]), ['scenarios' => $scenarios])
            ->assertSuccessful();

        $saved = SimulationMapService::scenariosFor($proposal->fresh());

        $this->assertCount(5, $saved);
        $this->assertSame($types, array_column($saved, 'type'));
        $this->assertSame('Taxa variável 6 meses', $saved[0]['type_label']);
        $this->assertSame('Euribor 6M + spread 0,85%', $saved[0]['banks'][0]['estrutura_taxa']);
    }

    /** An unknown scenario type is rejected instead of silently stored. */
    public function test_an_unknown_scenario_type_is_refused(): void
    {
        $proposal = $this->makeProcess();

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-simulation-map', ['id' => $proposal->id]), [
                'scenarios' => [[
                    'name' => null,
                    'type' => 'taxa_inventada',
                    'banks' => [['name' => 'CGD', 'expenses' => [], 'rates' => []]],
                ]],
            ])
            ->assertSessionHasErrors('scenarios.0.type');
    }

    /** Maps filled before LF-343 keep working: no type, same behaviour. */
    public function test_legacy_scenarios_without_a_type_still_load(): void
    {
        $proposal = $this->makeProcess('Transferência');

        FundingSimulationMap::create([
            'proposal_id' => $proposal->id,
            'scenario_index' => 0,
            'scenario_name' => 'Cenário 1',
            'bank_name' => 'CGD',
            'prestacao' => '350,00€',
        ]);

        $scenarios = SimulationMapService::scenariosFor($proposal);

        $this->assertCount(1, $scenarios);
        $this->assertNull($scenarios[0]['type']);
        $this->assertSame('Cenário 1', $scenarios[0]['name']);
        $this->assertTrue(SimulationMapService::scenarioIsFilled($scenarios[0]));
    }

    /**
     * LF-1090: the PDF hides the scenario chrome unless the process really has
     * more than one FILLED scenario. Columns inherited from the process (the
     * acquisition/loan amounts) do not make a scenario "filled".
     */
    public function test_only_scenarios_with_values_count_as_filled(): void
    {
        $proposal = $this->makeProcess();

        FundingSimulationMap::create([
            'proposal_id' => $proposal->id,
            'scenario_index' => 0,
            'scenario_type' => 'mista',
            'bank_name' => 'CGD',
            'prestacao' => '683,20€',
        ]);
        // Um cenário criado mas ainda por preencher: só herda os valores do processo.
        FundingSimulationMap::create([
            'proposal_id' => $proposal->id,
            'scenario_index' => 1,
            'scenario_type' => 'fixa',
            'bank_name' => 'CGD',
            'valor_aquisicao' => '200000,00€',
            'loan_amount' => '160000,00€',
        ]);

        $scenarios = SimulationMapService::scenariosFor($proposal);

        $this->assertTrue(SimulationMapService::scenarioIsFilled($scenarios[0]));
        $this->assertFalse(SimulationMapService::scenarioIsFilled($scenarios[1]));
        $this->assertSame(1, SimulationMapService::filledScenarioCount($scenarios));
    }

    /**
     * LF-1092: the FINE is registered under the bank's full name while the map
     * column is the short code — the old exact match dropped it and the client
     * saw a bank with no FINE.
     */
    public function test_a_fine_registered_under_the_long_bank_name_matches_the_short_column(): void
    {
        $proposal = $this->makeProcess();

        foreach (['CGD', 'BPI'] as $bank) {
            FundingSimulationMap::create([
                'proposal_id' => $proposal->id,
                'scenario_index' => 0,
                'bank_name' => $bank,
                'prestacao' => '350,00€',
            ]);
        }

        $fine = BankFine::create([
            'proposal_id' => $proposal->id,
            'bank_name' => 'Caixa Geral de Depósitos',
            'path' => 'fines/x.pdf',
            'original_name' => 'fine-cgd.pdf',
        ]);

        $scenario = SimulationMapService::scenariosFor($proposal)[0];
        $fines = SimulationMapService::finesForScenario($proposal, $scenario);

        $this->assertSame($fine->id, $fines['CGD'] ?? null);
        // O BPI não tem FINE: fica sem entrada (a página mostra "Sem FINE").
        $this->assertArrayNotHasKey('BPI', $fines);
    }

    /**
     * MED-1 (#190 review): quando o banco reemite a FINE corrigida, o cliente
     * tem de ver a NOVA, não a que foi substituída.
     */
    public function test_the_newest_fine_per_bank_wins(): void
    {
        $proposal = $this->makeProcess();
        FundingSimulationMap::create([
            'proposal_id' => $proposal->id,
            'scenario_index' => 0,
            'bank_name' => 'CGD',
            'prestacao' => '350,00€',
        ]);

        $old = BankFine::create([
            'proposal_id' => $proposal->id,
            'bank_name' => 'Caixa Geral de Depósitos',
            'path' => 'fines/cgd-v1.pdf',
            'original_name' => 'fine-cgd-v1.pdf',
        ]);
        // Grafia diferente do MESMO banco: o canónico é que decide, não a string.
        $new = BankFine::create([
            'proposal_id' => $proposal->id,
            'bank_name' => 'CGD',
            'path' => 'fines/cgd-v2.pdf',
            'original_name' => 'fine-cgd-v2.pdf',
        ]);

        $this->assertGreaterThan($old->id, $new->id);

        $scenario = SimulationMapService::scenariosFor($proposal)[0];
        $fines = SimulationMapService::finesForScenario($proposal, $scenario);

        $this->assertSame($new->id, $fines['CGD'] ?? null);
    }

    /**
     * MED-5 (#190 review): um PATCH sem bank_contact_id não pode apagar um
     * bank_name em texto livre — isso devolvia a FINE ao balde "não aparece ao
     * cliente" sem ninguém o pedir.
     */
    public function test_assigning_no_bank_does_not_wipe_a_free_text_bank_name(): void
    {
        $proposal = $this->makeProcess();
        $fine = BankFine::create([
            'proposal_id' => $proposal->id,
            'bank_name' => 'BANCO SEM CONTACTO',
            'path' => 'fines/livre.pdf',
            'original_name' => 'livre.pdf',
        ]);

        $this->actingAs($this->creditManager)
            ->patch(
                route('process.fines.assign-bank', ['id' => $proposal->id, 'fineId' => $fine->id]),
                ['bank_contact_id' => null]
            )
            ->assertRedirect();

        $this->assertSame('BANCO SEM CONTACTO', $fine->fresh()->bank_name);
    }

    /** A FINE with no bank can be associated afterwards instead of re-uploaded. */
    public function test_a_fine_without_a_bank_can_be_assigned_later(): void
    {
        $proposal = $this->makeProcess();
        FundingSimulationMap::create([
            'proposal_id' => $proposal->id,
            'scenario_index' => 0,
            'bank_name' => 'CGD',
            'prestacao' => '350,00€',
        ]);

        $contact = BankContact::create(['bank_name' => 'Caixa Geral de Depósitos']);
        $fine = BankFine::create([
            'proposal_id' => $proposal->id,
            'bank_name' => null,
            'path' => 'fines/y.pdf',
            'original_name' => 'sem-banco.pdf',
        ]);

        $scenario = SimulationMapService::scenariosFor($proposal)[0];
        $this->assertSame([], SimulationMapService::finesForScenario($proposal, $scenario));

        $this->actingAs($this->creditManager)
            ->patch(
                route('process.fines.assign-bank', ['id' => $proposal->id, 'fineId' => $fine->id]),
                ['bank_contact_id' => $contact->id]
            )
            ->assertRedirect();

        $this->assertSame('Caixa Geral de Depósitos', $fine->fresh()->bank_name);
        $this->assertSame(
            $fine->id,
            SimulationMapService::finesForScenario($proposal, $scenario)['CGD'] ?? null
        );
    }

    /** A fine id from another process is a 404, never a cross-process edit. */
    public function test_assigning_a_bank_is_scoped_to_the_fines_own_process(): void
    {
        $mine = $this->makeProcess();
        $other = $this->makeProcess();

        $contact = BankContact::create(['bank_name' => 'Banco BPI']);
        $fine = BankFine::create([
            'proposal_id' => $other->id,
            'bank_name' => null,
            'path' => 'fines/z.pdf',
            'original_name' => 'de-outro-processo.pdf',
        ]);

        $this->actingAs($this->creditManager)
            ->patch(
                route('process.fines.assign-bank', ['id' => $mine->id, 'fineId' => $fine->id]),
                ['bank_contact_id' => $contact->id]
            )
            ->assertNotFound();

        $this->assertNull($fine->fresh()->bank_name);
    }

    /**
     * A map filled before the columns changed (only the legacy "valor_credito")
     * is a real comparison: it must stay sendable even though the display rule
     * does not count it as a "filled scenario".
     */
    public function test_a_legacy_only_scenario_still_counts_as_having_values(): void
    {
        $proposal = $this->makeProcess();

        FundingSimulationMap::create([
            'proposal_id' => $proposal->id,
            'scenario_index' => 0,
            'bank_name' => 'CGD',
            'mensalidade' => '150000,00€', // coluna legada "Valor do crédito"
        ]);

        $scenario = SimulationMapService::scenariosFor($proposal)[0];

        $this->assertFalse(SimulationMapService::scenarioIsFilled($scenario));
        $this->assertTrue(SimulationMapService::scenarioHasAnyValue($scenario));
    }

    /**
     * The client must never receive a link to an empty comparison. With the
     * five rate scenarios, one click on "+ Cenário de taxa" makes the active
     * tab an empty one.
     */
    public function test_the_report_cannot_be_sent_on_an_empty_scenario(): void
    {
        $proposal = $this->makeProcess();

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => FundingProposal::where('proposal_id', $proposal->id)->value('id'),
            'name' => 'Maria Silva',
            'email' => 'maria@teste.pt',
            'phone_number' => '912345679',
            'first_holder' => true,
        ])->save();

        // Cenário 0 preenchido, cenário 1 criado e ainda vazio.
        FundingSimulationMap::create([
            'proposal_id' => $proposal->id,
            'scenario_index' => 0,
            'scenario_type' => 'mista',
            'bank_name' => 'CGD',
            'prestacao' => '683,20€',
        ]);
        FundingSimulationMap::create([
            'proposal_id' => $proposal->id,
            'scenario_index' => 1,
            'scenario_type' => 'fixa',
            'bank_name' => 'CGD',
            'valor_aquisicao' => '200000,00€',
        ]);

        $this->actingAs($this->creditManager)
            ->post(route('process.client-report.save', ['id' => $proposal->id]), [
                'body' => 'Segue a comparação.',
                'action' => 'send',
                'scenario_index' => 1,
            ])
            ->assertSessionHasErrors('body');

        // Sem token: o link de escolha nunca chegou a ser criado.
        $this->assertNull($proposal->fresh()->bank_choice_token);
    }
}
