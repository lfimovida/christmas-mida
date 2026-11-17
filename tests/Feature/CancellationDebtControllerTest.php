<?php

namespace Tests\Feature;

use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\CommissionAdjustment;
use App\Models\CommissionStatus;
use App\Models\User;
use Database\Seeders\CommissionStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The cancellation-debt page and its JSON sibling are bound to ONE agent — the
 * {user} route parameter. Everything they show (the month-by-month commission
 * history and the "Total a Receber" headline) is produced by
 * CancellationDebtController::commissionHistoryFor(), whose only scoping is a
 * single `where('user_id', $user->id)`.
 *
 * Until this file existed no test touched the controller or the route at all —
 * the suite exercised the calculator services only. That gap is the point of
 * every test below: each one seeds a SECOND agent whose commissions must never
 * appear. Without that second agent the assertions still pass with the `where`
 * deleted, which is exactly how a dropped scope reaches production.
 */
class CancellationDebtControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $agent;
    private User $otherAgent;
    private CommissionStatus $pendingPayment;
    private CommissionStatus $pendingReceipt;
    private CommissionStatus $paid;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'FinancialDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');

        $this->agent = User::factory()->create(['name' => 'Agente Ligado']);
        $this->agent->assignRole('Consultant');

        $this->otherAgent = User::factory()->create(['name' => 'Agente Alheio']);
        $this->otherAgent->assignRole('Consultant');

        // Seed the real status table rather than hand-rolling rows: the
        // controller keys off the slugs, so the test must use the same ones
        // production does.
        $this->seed(CommissionStatusSeeder::class);
        $this->pendingReceipt = CommissionStatus::where('slug', 'pending-receipt')->firstOrFail();
        $this->pendingPayment = CommissionStatus::where('slug', 'pending-payment')->firstOrFail();
        $this->paid = CommissionStatus::where('slug', 'paid')->firstOrFail();
    }

    private function commissionFor(User $user, CommissionStatus $status, int $year, int $month, float $net, array $extra = []): Commission
    {
        return Commission::create(array_merge([
            'user_id' => $user->id,
            'commission_status_id' => $status->id,
            'year' => $year,
            'month' => $month,
            'gross_commission' => $net,
            'net_amount' => $net,
            'retention_fund' => 0,
            'commission_refund_total' => 0,
            'total_api' => 0,
            'total_charged' => 0,
        ], $extra));
    }

    /**
     * JSON-decoded money comes back as int when the value is whole (100) and
     * float otherwise, so assertSame() on a float literal is a coin toss.
     * Compare in cents instead — exact, and independent of the encoding.
     */
    private function assertMoney(float $expected, mixed $actual, string $message = ''): void
    {
        $this->assertSame((int) round($expected * 100), (int) round(((float) $actual) * 100), $message);
    }

    /** The same comparison as a Closure, for AssertableInertia::where(). */
    private function money(float $expected): \Closure
    {
        return fn ($actual) => (int) round(((float) $actual) * 100) === (int) round($expected * 100);
    }

    // ------------------------------------------------------------------
    // The Inertia page
    // ------------------------------------------------------------------

    public function test_the_page_lists_only_the_bound_agents_commissions(): void
    {
        // Bound agent: two months.
        $this->commissionFor($this->agent, $this->pendingPayment, 2026, 5, 100.00);
        $this->commissionFor($this->agent, $this->pendingReceipt, 2026, 6, 200.00);

        // A different agent, same months, deliberately distinctive amounts.
        $this->commissionFor($this->otherAgent, $this->pendingPayment, 2026, 5, 777.77);
        $this->commissionFor($this->otherAgent, $this->pendingReceipt, 2026, 6, 888.88);

        $this->actingAs($this->ceo)
            ->get(route('cancellation-debt.page', $this->agent))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Comissoes/CancellationDebt')
                ->where('agent.id', $this->agent->id)
                ->has('commission_history', 2)
                // Newest first: June before May.
                ->where('commission_history.0.month', 6)
                ->where('commission_history.0.net_amount', $this->money(200.00))
                ->where('commission_history.1.month', 5)
                ->where('commission_history.1.net_amount', $this->money(100.00))
                ->where('total_receivable', $this->money(300.00))
            );
    }

    public function test_the_page_total_receivable_ignores_the_other_agents_outstanding_money(): void
    {
        $this->commissionFor($this->agent, $this->pendingPayment, 2026, 5, 100.00);

        // 10 000 € of somebody else's outstanding commissions. If the scope is
        // dropped these land in the same sum and the headline becomes a number
        // the company does not owe this agent.
        foreach (range(1, 10) as $month) {
            $this->commissionFor($this->otherAgent, $this->pendingPayment, 2025, $month, 1000.00);
        }

        $this->actingAs($this->ceo)
            ->get(route('cancellation-debt.page', $this->agent))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('commission_history', 1)
                ->where('total_receivable', $this->money(100.00))
            );
    }

    public function test_an_agent_with_no_commissions_sees_an_empty_history_not_everybody_elses(): void
    {
        $this->commissionFor($this->otherAgent, $this->pendingPayment, 2026, 5, 500.00);
        $this->commissionFor($this->otherAgent, $this->pendingReceipt, 2026, 6, 600.00);

        $this->actingAs($this->ceo)
            ->get(route('cancellation-debt.page', $this->agent))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('commission_history', 0)
                ->where('total_receivable', $this->money(0.00))
            );
    }

    // ------------------------------------------------------------------
    // The JSON summary endpoint — same helper, same scope, same hazard
    // ------------------------------------------------------------------

    public function test_the_summary_json_lists_only_the_bound_agents_commissions(): void
    {
        $this->commissionFor($this->agent, $this->pendingPayment, 2026, 5, 100.00);
        $this->commissionFor($this->otherAgent, $this->pendingPayment, 2026, 5, 777.77);
        $this->commissionFor($this->otherAgent, $this->pendingReceipt, 2026, 6, 888.88);

        $response = $this->actingAs($this->ceo)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertOk();

        $payload = $response->json();

        $this->assertSame($this->agent->id, $payload['user_id']);
        $this->assertCount(1, $payload['commission_history']);
        $this->assertMoney(100.00, $payload['total_receivable']);
        $this->assertSame(
            [10000],
            array_map(
                fn ($n) => (int) round(((float) $n) * 100),
                array_column($payload['commission_history'], 'net_amount')
            )
        );
    }

    /**
     * Only `pending-receipt` and `pending-payment` are money still owed. A
     * `paid` month must still be LISTED (it is history) but must not inflate
     * the headline — and neither must anybody else's paid or unpaid months.
     */
    public function test_only_outstanding_statuses_of_this_agent_count_towards_the_total(): void
    {
        $this->commissionFor($this->agent, $this->pendingReceipt, 2026, 4, 50.00);
        $this->commissionFor($this->agent, $this->pendingPayment, 2026, 5, 25.00);
        $this->commissionFor($this->agent, $this->paid, 2026, 6, 900.00);

        $this->commissionFor($this->otherAgent, $this->pendingReceipt, 2026, 4, 4000.00);
        $this->commissionFor($this->otherAgent, $this->paid, 2026, 5, 5000.00);

        $response = $this->actingAs($this->ceo)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertOk();

        $payload = $response->json();

        $this->assertCount(3, $payload['commission_history']);
        $this->assertMoney(75.00, $payload['total_receivable']);
        $this->assertSame(
            [false, true, true],   // June paid, May and April outstanding
            array_column($payload['commission_history'], 'is_outstanding')
        );
    }

    /**
     * "Total Líquido" is the stored net PLUS the manual acertos. The adjustment
     * rows are reached through the relation, so they are scoped by the parent
     * commission — seeding the other agent an adjustment proves it.
     */
    public function test_adjustments_are_summed_per_commission_and_not_across_agents(): void
    {
        $mine = $this->commissionFor($this->agent, $this->pendingPayment, 2026, 5, 100.00);
        $theirs = $this->commissionFor($this->otherAgent, $this->pendingPayment, 2026, 5, 100.00);

        CommissionAdjustment::create([
            'commission_id' => $mine->id,
            'description' => 'Acerto meu',
            'amount' => 10.00,
            'category' => 'correction',
            'created_by' => $this->ceo->id,
        ]);

        CommissionAdjustment::create([
            'commission_id' => $theirs->id,
            'description' => 'Acerto alheio',
            'amount' => 999.00,
            'category' => 'correction',
            'created_by' => $this->ceo->id,
        ]);

        $payload = $this->actingAs($this->ceo)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertOk()
            ->json();

        $this->assertCount(1, $payload['commission_history']);
        $this->assertMoney(10.00, $payload['commission_history'][0]['adjustments_total']);
        $this->assertMoney(110.00, $payload['commission_history'][0]['net_amount']);
        $this->assertMoney(110.00, $payload['total_receivable']);
    }

    /**
     * The retention-fund headline reads commissions directly rather than
     * through commissionHistoryFor(), so it carries its own `where('user_id')`
     * and its own way of losing it.
     */
    public function test_the_retention_fund_total_is_scoped_to_the_bound_agent(): void
    {
        $this->agent->update(['opening_retention_fund' => 20.00]);
        $this->otherAgent->update(['opening_retention_fund' => 5000.00]);

        $this->commissionFor($this->agent, $this->pendingPayment, 2026, 5, 100.00, ['retention_fund' => 30.00]);
        $this->commissionFor($this->otherAgent, $this->pendingPayment, 2026, 5, 100.00, ['retention_fund' => 7000.00]);

        $payload = $this->actingAs($this->ceo)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertOk()
            ->json();

        $this->assertMoney(50.00, $payload['retention_fund']);
    }

    // ------------------------------------------------------------------
    // Route-level authorisation (role:CEO|FinancialDirector on the group)
    // ------------------------------------------------------------------

    public function test_a_consultant_cannot_reach_another_agents_debt_page(): void
    {
        $this->commissionFor($this->agent, $this->pendingPayment, 2026, 5, 100.00);

        // RoleMiddleware bounces a browser request to the homepage rather than
        // rendering a 403 page; the JSON sibling gets the real status code.
        $this->actingAs($this->otherAgent)
            ->get(route('cancellation-debt.page', $this->agent))
            ->assertRedirect(route('homepage'));

        $this->actingAs($this->otherAgent)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertForbidden();
    }

    /**
     * Not even his OWN page: the group is role-gated, not owner-gated, so a
     * consultant is refused regardless of which {user} he asks for.
     */
    public function test_a_consultant_cannot_reach_even_his_own_debt_page(): void
    {
        $this->commissionFor($this->otherAgent, $this->pendingPayment, 2026, 5, 100.00);

        $this->actingAs($this->otherAgent)
            ->get(route('cancellation-debt.page', $this->otherAgent))
            ->assertRedirect(route('homepage'));
    }

    public function test_a_guest_is_redirected_to_login(): void
    {
        $this->get(route('cancellation-debt.page', $this->agent))
            ->assertRedirect(route('login'));
    }

    public function test_the_financial_director_may_reach_the_page(): void
    {
        $financial = User::factory()->create();
        $financial->assignRole('FinancialDirector');

        $this->commissionFor($this->agent, $this->pendingPayment, 2026, 5, 100.00);

        $this->actingAs($financial)
            ->get(route('cancellation-debt.page', $this->agent))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('total_receivable', $this->money(100.00)));
    }

    // ------------------------------------------------------------------
    // LF-100722 — the opening-balances editor and the consultant's credit
    // ------------------------------------------------------------------

    private function importedRow(User $user, float $amount, string $description): CancellationDebtBalance
    {
        $row = CancellationDebtBalance::create([
            'user_id' => $user->id,
            'entry_type' => 'imported',
            'amount' => $amount,
            'balance_after' => $amount,
            'description' => $description,
            'commission_id' => null,
            'performed_by' => null,
        ]);
        CancellationDebtBalance::recalculateBalancesFor($user->id);

        return $row;
    }

    public function test_the_page_shows_the_opening_credit_apart_and_never_as_the_debt_to_edit(): void
    {
        $this->importedRow($this->agent, 120.00, 'Dívida real de cancelados');
        $this->importedRow($this->agent, -500.00, 'Crédito: comissões em atraso');

        $this->actingAs($this->ceo)
            ->get(route('cancellation-debt.page', $this->agent))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('opening_debt', $this->money(120.00))
                ->where('opening_credit', $this->money(500.00)));
    }

    public function test_saving_only_the_retention_fund_leaves_the_credit_untouched(): void
    {
        $credit = $this->importedRow($this->agent, -500.00, 'Crédito: comissões em atraso');

        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.opening-balances', $this->agent), ['opening_retention' => 80])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertMoney(-500.00, $credit->fresh()?->amount, 'o crédito do consultor ficou como estava');
        $this->assertMoney(80.00, $this->agent->fresh()->opening_retention_fund);
    }

    public function test_setting_the_opening_debt_to_zero_does_not_delete_the_credit(): void
    {
        $credit = $this->importedRow($this->agent, -500.00, 'Crédito: comissões em atraso');

        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.opening-balances', $this->agent), ['opening_debt' => 0, 'opening_retention' => 0])
            ->assertOk();

        $this->assertNotNull($credit->fresh(), 'pôr a dívida a 0 apagava o crédito');
        $this->assertMoney(-500.00, $credit->fresh()->amount);
    }

    public function test_a_positive_opening_debt_is_a_new_debt_row_and_never_flips_the_credit(): void
    {
        $credit = $this->importedRow($this->agent, -500.00, 'Crédito: comissões em atraso');

        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.opening-balances', $this->agent), ['opening_debt' => 300])
            ->assertOk()
            ->assertJsonPath('opening_debt', 300)
            ->assertJsonPath('opening_credit', 500);

        $this->assertMoney(-500.00, $credit->fresh()->amount, 'o crédito virava dívida de 300');
        $this->assertSame(1, CancellationDebtBalance::where('user_id', $this->agent->id)
            ->where('entry_type', 'imported')->where('amount', '>', 0)->count());
    }

    public function test_editing_the_debt_replaces_only_the_debt_row(): void
    {
        $debt = $this->importedRow($this->agent, 120.00, 'Dívida real de cancelados');
        $credit = $this->importedRow($this->agent, -500.00, 'Crédito: comissões em atraso');

        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.opening-balances', $this->agent), ['opening_debt' => 0])
            ->assertOk();

        $this->assertNull($debt->fresh(), 'a dívida a 0 remove a linha de dívida');
        $this->assertMoney(-500.00, $credit->fresh()?->amount);
    }

    public function test_the_excel_import_refuses_to_write_without_sign_reviewed_even_with_force(): void
    {
        $credit = $this->importedRow($this->agent, -500.00, 'Crédito: comissões em atraso');

        $this->artisan('import:cancellation-debt-excel', ['atraso' => '/nonexistent.xlsx', '--force' => true])
            ->expectsOutputToContain('LF-100722')
            ->assertFailed();

        $this->assertMoney(-500.00, $credit->fresh()->amount);
    }
}
