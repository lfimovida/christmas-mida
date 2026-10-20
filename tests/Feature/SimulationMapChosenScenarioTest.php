<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1109 — the process detail tells the Mapa de Simulações WHICH tab holds the
 * offer the client chose, so the green "Escolha do cliente" highlight lands on
 * that tab only.
 *
 * bank_selected_scenario_index is an array position the map autosave renumbers,
 * so the prop resolves it against the fingerprint stored at choice time and
 * fails closed (no tab) when a different scenario now sits at that position.
 */
class SimulationMapChosenScenarioTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    /**
     * A credit process whose map has CGD in two rate scenarios.
     *
     * @param  array<string, mixed>  $choice
     */
    private function makeProcess(array $choice): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->creditManager->id,
            'stage'              => 'Banco Selecionado',
            'priority'           => 'media',
        ]);

        FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);

        foreach ([[0, 'fixa'], [1, 'variavel_6m']] as [$index, $type]) {
            foreach (['CGD', 'BPI'] as $bank) {
                FundingSimulationMap::create([
                    'proposal_id'    => $proposal->id,
                    'scenario_index' => $index,
                    'scenario_type'  => $type,
                    'bank_name'      => $bank,
                    'prestacao'      => '450,00€',
                ]);
            }
        }

        $proposal->forceFill(array_merge([
            'selected_bank_name' => 'CGD',
            'bank_selected_at'   => now(),
        ], $choice))->save();

        return $proposal->fresh();
    }

    /** The bankChoice prop, as the detail page receives it. */
    private function bankChoice(Proposal $proposal): array
    {
        $response = $this->actingAs($this->creditManager)
            ->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        return $response->viewData('page')['props']['bankChoice'];
    }

    public function test_the_detail_payload_carries_each_scenarios_fingerprint(): void
    {
        // LF-100522: the map compares these, it never hashes in the browser.
        $proposal = $this->makeProcess([]);
        FundingSimulationMap::where('proposal_id', $proposal->id)->where('scenario_index', 1)->update(['scenario_key' => 'x1']);
        foreach (['CGD', 'BPI'] as $bank) {
            FundingSimulationMap::create([
                'proposal_id'    => $proposal->id,
                'scenario_index' => 2,
                'scenario_type'  => null,
                'scenario_name'  => 'Joana Martins',
                'bank_name'      => $bank,
                'prestacao'      => '450,00€',
            ]);
        }

        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();
        $scenarios = collect($response->viewData('page')['props']['proposal']['simulationScenarios'])->keyBy('index');

        $this->assertSame('type:fixa', $scenarios[0]['fingerprint']);
        $this->assertSame('type:variavel_6m#x1', $scenarios[1]['fingerprint']);
        $this->assertSame('name#' . hash('sha256', 'Joana Martins'), $scenarios[2]['fingerprint']);
        foreach ($scenarios as $scenario) {
            $this->assertSame(\App\Services\SimulationMapService::scenarioFingerprint($scenario), $scenario['fingerprint']);
        }
    }

    public function test_the_chosen_scenario_reaches_the_map(): void
    {
        $proposal = $this->makeProcess([
            'bank_selected_scenario_index'       => 1,
            'bank_selected_scenario_fingerprint' => 'type:variavel_6m',
        ]);

        $choice = $this->bankChoice($proposal);

        $this->assertSame('CGD', $choice['selected_bank_name']);
        $this->assertSame(1, $choice['selected_scenario_index']);
        $this->assertSame('type:variavel_6m', $choice['selected_scenario_fingerprint']);
        $this->assertFalse($choice['scenario_unresolved']);
    }

    public function test_a_different_scenario_at_the_chosen_position_is_unresolved(): void
    {
        // The client chose CGD on "Taxa mista" at position 1; a tab above it was
        // deleted and "Taxa variável 6 meses" moved into position 1. Highlighting
        // position 1 would present an offer the client never accepted.
        $proposal = $this->makeProcess([
            'bank_selected_scenario_index'       => 1,
            'bank_selected_scenario_fingerprint' => 'type:mista',
        ]);

        $choice = $this->bankChoice($proposal);

        $this->assertNull($choice['selected_scenario_index']);
        $this->assertTrue($choice['scenario_unresolved']);
    }

    public function test_a_chosen_position_that_no_longer_exists_is_unresolved(): void
    {
        $proposal = $this->makeProcess([
            'bank_selected_scenario_index'       => 4,
            'bank_selected_scenario_fingerprint' => 'type:fixa',
        ]);

        $choice = $this->bankChoice($proposal);

        $this->assertNull($choice['selected_scenario_index']);
        $this->assertTrue($choice['scenario_unresolved']);
    }

    public function test_a_choice_recorded_without_a_scenario_stays_name_only(): void
    {
        $proposal = $this->makeProcess(['bank_selected_scenario_index' => null]);

        $choice = $this->bankChoice($proposal);

        $this->assertNull($choice['selected_scenario_index']);
        $this->assertFalse($choice['scenario_unresolved']);
    }

    public function test_no_choice_means_no_scenario(): void
    {
        $proposal = $this->makeProcess([
            'selected_bank_name'           => null,
            'bank_selected_at'             => null,
            'bank_selected_scenario_index' => 0,
        ]);

        $choice = $this->bankChoice($proposal);

        $this->assertNull($choice['selected_scenario_index']);
        $this->assertFalse($choice['scenario_unresolved']);
    }
}
