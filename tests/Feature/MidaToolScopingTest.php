<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Database\Seeders\CommissionStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Query-level scoping of Mida's read tools.
 *
 * The catalog test pins WHICH tools a role is offered; this one pins WHAT they
 * return. Every case seeds a second, unrelated agent whose data must never
 * appear — without that second agent the assertions still pass with the scope
 * clause deleted, which is exactly how a dropped `where('user_id', …)` reaches
 * production. A tool answers questions about money and clients, so a leak here
 * is not a cosmetic bug.
 */
class MidaToolScopingTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $agent;
    private User $otherAgent;
    private User $director;
    private CommissionStatus $pendingPayment;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'FinancialDirector', 'Consultant', 'TeamDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ceo = User::factory()->create(['name' => 'Chefia']);
        $this->ceo->assignRole('CEO');

        $this->director = User::factory()->create(['name' => 'Diretor de Equipa']);
        $this->director->assignRole('TeamDirector');

        $this->agent = User::factory()->create(['name' => 'Agente Próprio', 'supervisor_id' => $this->director->id]);
        $this->agent->assignRole('Consultant');

        $this->otherAgent = User::factory()->create(['name' => 'Agente Alheio']);
        $this->otherAgent->assignRole('Consultant');

        $this->seed(CommissionStatusSeeder::class);
        $this->pendingPayment = CommissionStatus::where('slug', 'pending-payment')->firstOrFail();
    }

    private function registry(): MidaToolRegistry
    {
        return app(MidaToolRegistry::class);
    }

    /** Run a tool and decode its JSON payload. */
    private function call(string $tool, array $args, User $user): array
    {
        $result = $this->registry()->execute($tool, $args, $user);

        return [$result['ok'], json_decode($result['content'], true)];
    }

    private function commissionFor(User $user, int $year, int $month, float $net): Commission
    {
        return Commission::create([
            'user_id' => $user->id,
            'commission_status_id' => $this->pendingPayment->id,
            'year' => $year,
            'month' => $month,
            'gross_commission' => $net,
            'net_amount' => $net,
            'retention_fund' => 0,
            'commission_refund_total' => 0,
            'total_api' => 0,
            'total_charged' => 0,
        ]);
    }

    private function policyLine(Commission $commission, User $user, string $number, float $commissionValue): CommissionPolicy
    {
        return CommissionPolicy::create([
            'commission_id' => $commission->id,
            'user_id' => $user->id,
            'status' => 'A',
            'type' => 'P',
            'policy_number' => $number,
            'start_date' => '2026-01-01',
            'nif' => '999999990',
            'insurance_type' => 'Vida Pleno',
            'payment_splitting' => 'Anual',
            'total_api' => 1000,
            'total_commission' => $commissionValue,
            'charged_base_ammount' => 0,
            'base_api' => 1000,
            'base_rate' => 0.12,
            'base_commission' => $commissionValue,
            'charged_complementary_ammount' => 0,
            'complementary_api' => 0,
            'complementary_rate' => 0,
            'complementary_commission' => 0,
            'months_paid' => 1,
        ]);
    }

    // ------------------------------------------------------------ comissões --

    public function test_a_consultant_reads_his_own_published_commission(): void
    {
        $this->commissionFor($this->agent, 2026, 5, 100.00);
        GeneralSetting::publishCommissionMonth(2026, 5);

        [$ok, $data] = $this->call('get_commission_summary', ['year' => 2026, 'month' => 5], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame('Agente Próprio', $data['user']);
        $this->assertSame(100.0, (float) $data['net_amount']);
    }

    public function test_an_unpublished_month_is_hidden_from_a_consultant_but_not_from_the_ceo(): void
    {
        $this->commissionFor($this->agent, 2026, 6, 250.00);

        [$ok, $data] = $this->call('get_commission_summary', ['year' => 2026, 'month' => 6], $this->agent);
        $this->assertFalse($ok);
        $this->assertStringContainsString('publicada', $data['error']);

        // The CEO reads the same month regardless of publication.
        [$ok, $data] = $this->call('get_commission_summary', ['year' => 2026, 'month' => 6, 'user_id' => $this->agent->id], $this->ceo);
        $this->assertTrue($ok);
        $this->assertSame(250.0, (float) $data['net_amount']);
    }

    public function test_a_consultant_cannot_read_another_consultants_commission(): void
    {
        $this->commissionFor($this->otherAgent, 2026, 5, 777.77);
        GeneralSetting::publishCommissionMonth(2026, 5);

        [$ok, $data] = $this->call(
            'get_commission_summary',
            ['year' => 2026, 'month' => 5, 'user_id' => $this->otherAgent->id],
            $this->agent
        );

        $this->assertFalse($ok);
        $this->assertStringNotContainsString('777', json_encode($data));
    }

    public function test_a_team_director_cannot_read_a_subordinates_commission(): void
    {
        // Deliberate: there is no team-level scoping anywhere in the commission
        // domain — /comissoes is self-only for everybody but CEO/FD — so the tool
        // must not invent one.
        $this->commissionFor($this->agent, 2026, 5, 321.00);
        GeneralSetting::publishCommissionMonth(2026, 5);

        [$ok] = $this->call(
            'get_commission_summary',
            ['year' => 2026, 'month' => 5, 'user_id' => $this->agent->id],
            $this->director
        );

        $this->assertFalse($ok);
    }

    public function test_commission_months_listing_only_returns_published_months_of_the_caller(): void
    {
        $this->commissionFor($this->agent, 2026, 4, 10.00);
        $this->commissionFor($this->agent, 2026, 5, 20.00);
        $this->commissionFor($this->otherAgent, 2026, 4, 999.00);
        GeneralSetting::publishCommissionMonth(2026, 4);

        [$ok, $data] = $this->call('list_commission_months', [], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame(1, $data['returned']);
        $this->assertSame(4, $data['months'][0]['month']);
        $this->assertStringNotContainsString('999', json_encode($data));
    }

    public function test_commission_policy_lines_are_scoped_to_the_callers_commission(): void
    {
        $mine = $this->commissionFor($this->agent, 2026, 5, 100.00);
        $theirs = $this->commissionFor($this->otherAgent, 2026, 5, 900.00);
        $this->policyLine($mine, $this->agent, 'AP-0001', 50.00);
        $this->policyLine($theirs, $this->otherAgent, 'AP-9999', 900.00);
        GeneralSetting::publishCommissionMonth(2026, 5);

        [$ok, $data] = $this->call('list_commission_policies', ['year' => 2026, 'month' => 5], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame(1, $data['returned']);
        $this->assertSame('AP-0001', $data['lines'][0]['policy_number']);
        $this->assertStringNotContainsString('AP-9999', json_encode($data));
    }

    public function test_debt_and_retention_is_self_scoped(): void
    {
        [$ok, $data] = $this->call('get_debt_and_retention', ['user_id' => $this->otherAgent->id], $this->agent);

        $this->assertFalse($ok);

        [$ok, $data] = $this->call('get_debt_and_retention', [], $this->agent);
        $this->assertTrue($ok);
        $this->assertSame('Agente Próprio', $data['user']);
    }

    // --------------------------------------------------------------- leads --

    private function leadFor(?User $owner, string $name, array $extra = []): Lead
    {
        return Lead::create(array_merge([
            'name' => $name,
            'source' => 'pessoal',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'none',
            'owner_id' => $owner?->id,
        ], $extra));
    }

    public function test_a_consultant_does_not_see_another_consultants_owned_lead(): void
    {
        $this->leadFor($this->agent, 'Cliente Meu');
        $this->leadFor($this->otherAgent, 'Cliente Alheio');

        [$ok, $data] = $this->call('list_leads', [], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame(1, $data['total_matching']);
        $this->assertSame('Cliente Meu', $data['leads'][0]['name']);
    }

    public function test_a_lead_sitting_in_the_central_pool_is_visible_to_everyone(): void
    {
        $this->leadFor(null, 'Lead do Centro', ['source' => 'centro_lf', 'pool_state' => 'pool']);

        [$ok, $data] = $this->call('list_leads', [], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame('Lead do Centro', $data['leads'][0]['name']);
    }

    public function test_lead_pipeline_counts_respect_the_same_scope(): void
    {
        $this->leadFor($this->agent, 'Meu 1');
        $this->leadFor($this->agent, 'Meu 2', ['status' => 'ganho']);
        $this->leadFor($this->otherAgent, 'Alheio', ['status' => 'ganho']);

        [$ok, $data] = $this->call('get_leads_pipeline_counts', [], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame(2, $data['total']);
        $this->assertSame(1, $data['by_status']['novo']);
        $this->assertSame(1, $data['by_status']['ganho']);
    }

    // -------------------------------------------------------------- equipa --

    public function test_a_team_director_sees_his_downline_and_nobody_else(): void
    {
        [$ok, $data] = $this->call('list_team_members', [], $this->director);

        $this->assertTrue($ok);
        $this->assertSame(1, $data['total_matching']);
        $this->assertSame('Agente Próprio', $data['members'][0]['name']);
    }

    public function test_a_consultant_cannot_ask_for_team_production(): void
    {
        [$ok, $data] = $this->call('get_production_summary', ['scope' => 'team'], $this->agent);

        $this->assertFalse($ok);
        $this->assertStringContainsString('equipa', $data['error']);
    }

    // -------------------------------------------------- escrita (dry-run) --

    public function test_add_lead_note_previews_without_writing_anything(): void
    {
        $lead = $this->leadFor($this->agent, 'Cliente Meu');

        [$ok, $data] = $this->call(
            'add_lead_note',
            ['lead_id' => $lead->id, 'note' => 'Ligar amanhã', 'dry_run' => true],
            $this->agent
        );

        $this->assertTrue($ok);
        $this->assertTrue($data['dry_run']);
        $this->assertSame(0, LeadActivity::where('lead_id', $lead->id)->count());
    }

    public function test_add_lead_note_without_dry_run_argument_still_only_previews(): void
    {
        $lead = $this->leadFor($this->agent, 'Cliente Meu');

        [$ok, $data] = $this->call('add_lead_note', ['lead_id' => $lead->id, 'note' => 'Nota'], $this->agent);

        $this->assertTrue($ok);
        $this->assertTrue($data['dry_run']);
        $this->assertSame(0, LeadActivity::where('lead_id', $lead->id)->count());
    }

    public function test_add_lead_note_refuses_a_lead_outside_the_callers_structure(): void
    {
        $lead = $this->leadFor($this->otherAgent, 'Cliente Alheio');

        [$ok] = $this->call(
            'add_lead_note',
            ['lead_id' => $lead->id, 'note' => 'Nota', 'dry_run' => true],
            $this->agent
        );

        $this->assertFalse($ok);
    }

    public function test_add_lead_note_persists_once_confirmed(): void
    {
        $this->actingAs($this->agent);
        $lead = $this->leadFor($this->agent, 'Cliente Meu');

        [$ok] = $this->call(
            'add_lead_note',
            ['lead_id' => $lead->id, 'note' => 'Ligou, ficou de pensar', 'dry_run' => false],
            $this->agent
        );

        $this->assertTrue($ok);
        $this->assertSame(1, LeadActivity::where('lead_id', $lead->id)->where('event', 'note')->count());
    }
}
