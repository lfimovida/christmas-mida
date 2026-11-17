<?php

namespace Tests\Feature;

use App\Http\Controllers\DevReminderDebugController;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100382 — the DEV reminder simulator card on the process page must follow
 * the rule of the route it calls (DevReminderDebugController::canSimulateFor):
 * CreditManager and CEO on any process, the Gestor(a) de Crédito
 * (CreditTeamManager) only on her own, nobody else, and never in production.
 * Before, the prop was just `!production`, so a Consultor or another GC saw a
 * button that answered «Não tem permissão…».
 */
class DevReminderDebugVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function process(User $owner): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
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
            'creator_id'         => $owner->id,
            'credit_manager_id'  => $owner->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'cliente@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    private function remindersEnabled(User $viewer, Proposal $proposal): bool
    {
        $response = $this->actingAs($viewer)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        return (bool) $response->viewData('page')['props']['devDebug']['remindersEnabled'];
    }

    public function test_the_card_shows_for_the_roles_and_processes_the_route_accepts(): void
    {
        $gc = $this->user('CreditTeamManager');
        $hers = $this->process($gc);

        $this->assertTrue($this->remindersEnabled($gc, $hers), 'GC on her own process');
        $this->assertTrue($this->remindersEnabled($this->user('CEO'), $hers), 'CEO on any process');
        $this->assertTrue($this->remindersEnabled($this->user('CreditManager'), $hers), 'Super GC on any process');
    }

    public function test_the_card_is_hidden_from_a_gc_on_somebody_elses_process_and_from_other_roles(): void
    {
        $proposal = $this->process($this->user('CreditTeamManager'));

        $viewers = [
            'another GC'         => $this->user('CreditTeamManager'),
            'Consultant'         => $this->user('Consultant'),
            'OperationsDirector' => $this->user('OperationsDirector'),
            'FinancialDirector'  => $this->user('FinancialDirector'),
        ];

        foreach ($viewers as $who => $viewer) {
            // The decision itself: the same function the route uses.
            $this->assertFalse(
                DevReminderDebugController::canSimulateFor($viewer, $proposal),
                "{$who} must not be offered the simulator"
            );

            // And the prop, whenever the page opens for that viewer at all
            // (some of them already get a 404 on the page itself).
            $page = $this->actingAs($viewer)->get("/processos/detalhe/{$proposal->id}");
            if ($page->status() === 200) {
                $this->assertFalse(
                    (bool) $page->viewData('page')['props']['devDebug']['remindersEnabled'],
                    "{$who} must not see the card"
                );
            }
        }
    }

    public function test_the_card_is_never_shown_in_production(): void
    {
        $ceo = $this->user('CEO');
        $proposal = $this->process($ceo);

        $this->app['env'] = 'production';

        $this->assertFalse($this->remindersEnabled($ceo, $proposal));
    }
}
