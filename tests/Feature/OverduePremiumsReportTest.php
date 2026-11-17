<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-1652 — «Prémios em atraso» (/comissoes/em-atraso). A página soma PRÉMIOS
 * (premium_commercial) de recibos em atraso, não comissões; tem de ser aberta
 * só pelo CEO e pela Direção Financeira e ter ligação a partir de «Comissões».
 */
class OverduePremiumsReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
    }

    private function user(string $role): User
    {
        $u = User::factory()->create(['email_verified_at' => now()]);
        $u->assignRole($role);

        return $u->fresh();
    }

    private function receipt(Policy $policy, string $status, float $premium, string $n): void
    {
        PolicyPayment::create([
            'policy_id' => $policy->id,
            'receipt_number' => $n,
            'payment_status' => $status,
            'premium_total' => $premium + 7,
            'premium_commercial' => $premium,
            'period_from' => '2026-09-01',
            'period_to' => '2026-09-30',
            'due_date' => '2026-09-01',
        ]);
    }

    private function seedReceipts(User $agent): void
    {
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        $type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        $policy = Policy::create([
            'number' => '07/165201', 'start_date' => '2025-01-01', 'is_reactivated' => false,
            'base_api' => 100, 'complementary_api' => 0, 'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id, 'policy_status_id' => $active->id, 'user_id' => $agent->id,
        ]);

        $this->receipt($policy, 'overdue', 10.50, 'A1');
        $this->receipt($policy, 'overdue', 4.50, 'A2');
        $this->receipt($policy, 'in_collection', 20.00, 'B1');
        $this->receipt($policy, 'pending_cancellation', 30.00, 'C1');
        $this->receipt($policy, 'cancelled', 40.00, 'D1');
        // Pago: fora do relatório.
        $this->receipt($policy, 'paid', 999.00, 'E1');
    }

    public function test_ceo_and_financial_director_see_premium_totals_per_status(): void
    {
        $agent = $this->user('Consultant');
        $this->seedReceipts($agent);

        foreach (['CEO', 'FinancialDirector'] as $role) {
            $this->actingAs($this->user($role))->get(route('commissions.overdue'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $p) => $p
                    ->component('Comissoes/OverdueReport')
                    ->where('totals.overdue_amount', 15)
                    ->where('totals.in_collection_amount', 20)
                    ->where('totals.pending_cancellation_amount', 30)
                    ->where('totals.cancelled_amount', 40)
                    ->where('totals.total_amount', 105)
                    ->where('totals.agents_affected', 1)
                    ->where('report.0.user_id', $agent->id)
                    ->where('report.0.overdue_count', 2));
        }
    }

    public function test_a_consultant_is_refused(): void
    {
        $response = $this->actingAs($this->user('Consultant'))->get(route('commissions.overdue'));
        // O middleware `role:` manda quem não tem o papel para fora (302), nunca 200.
        $this->assertContains($response->status(), [302, 403]);
    }

    public function test_the_commissions_page_links_to_the_report_only_for_the_two_roles(): void
    {
        foreach (['CEO', 'FinancialDirector'] as $role) {
            $this->actingAs($this->user($role))->get(route('commissions.financial'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $p) => $p->where('canOpenOverduePremiums', true));
        }

        // Quem não abre a página financeira não chega à ligação.
        $this->assertContains(
            $this->actingAs($this->user('Consultant'))->get(route('commissions.financial'))->status(),
            [302, 403]
        );
    }
}
