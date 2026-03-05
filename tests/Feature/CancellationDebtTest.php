<?php

namespace Tests\Feature;

use App\Models\CancellationDebtBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CancellationDebtTest extends TestCase
{
    use RefreshDatabase;

    protected User $ceo;
    protected User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'FinancialDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');

        $this->agent = User::factory()->create();
        $this->agent->assignRole('Consultant');
    }

    // -------------------------------------------------------
    // CancellationDebtBalance model unit tests
    // -------------------------------------------------------

    public function test_latest_balance_returns_zero_when_no_entries(): void
    {
        $this->assertSame(0.0, CancellationDebtBalance::latestBalanceFor($this->agent->id));
    }

    public function test_latest_balance_returns_last_balance_after(): void
    {
        CancellationDebtBalance::create([
            'user_id' => $this->agent->id,
            'entry_type' => 'debt_created',
            'amount' => 100.0,
            'balance_after' => 100.0,
            'description' => 'First debt',
        ]);

        CancellationDebtBalance::create([
            'user_id' => $this->agent->id,
            'entry_type' => 'debt_created',
            'amount' => 50.0,
            'balance_after' => 150.0,
            'description' => 'Second debt',
        ]);

        $this->assertSame(150.0, CancellationDebtBalance::latestBalanceFor($this->agent->id));
    }

    public function test_recalculate_balances_fixes_chain(): void
    {
        // Insert entries with intentionally wrong balance_after values
        $e1 = CancellationDebtBalance::create([
            'user_id' => $this->agent->id,
            'entry_type' => 'debt_created',
            'amount' => 200.0,
            'balance_after' => 999.0, // intentionally wrong
            'description' => 'Entry 1',
        ]);

        $e2 = CancellationDebtBalance::create([
            'user_id' => $this->agent->id,
            'entry_type' => 'manual_recovery',
            'amount' => -50.0,
            'balance_after' => 888.0, // intentionally wrong
            'description' => 'Entry 2',
        ]);

        CancellationDebtBalance::recalculateBalancesFor($this->agent->id);

        $this->assertSame(200.0, (float) $e1->fresh()->balance_after);
        $this->assertSame(150.0, (float) $e2->fresh()->balance_after);
        $this->assertSame(150.0, CancellationDebtBalance::latestBalanceFor($this->agent->id));
    }

    public function test_recalculate_balances_no_op_when_already_correct(): void
    {
        CancellationDebtBalance::create([
            'user_id' => $this->agent->id,
            'entry_type' => 'debt_created',
            'amount' => 300.0,
            'balance_after' => 300.0,
            'description' => 'Correct entry',
        ]);

        // Should not throw or produce wrong values
        CancellationDebtBalance::recalculateBalancesFor($this->agent->id);

        $this->assertSame(300.0, CancellationDebtBalance::latestBalanceFor($this->agent->id));
    }

    // -------------------------------------------------------
    // GET /comissoes/divida-cancelados/{user} — summary
    // -------------------------------------------------------

    public function test_guest_cannot_access_summary(): void
    {
        $this->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertUnauthorized();
    }

    public function test_consultant_cannot_access_summary(): void
    {
        // RoleMiddleware redirects unauthorized roles rather than returning 403
        $this->actingAs($this->agent)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertRedirect();
    }

    public function test_ceo_can_access_summary(): void
    {
        $this->actingAs($this->ceo)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertOk()
            ->assertJsonStructure(['user_id', 'user_name', 'debt_balance', 'retention_fund', 'ledger']);
    }

    public function test_summary_returns_correct_debt_balance(): void
    {
        CancellationDebtBalance::create([
            'user_id' => $this->agent->id,
            'entry_type' => 'debt_created',
            'amount' => 250.0,
            'balance_after' => 250.0,
            'description' => 'Test debt',
        ]);

        $this->actingAs($this->ceo)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertOk()
            ->assertJson(['debt_balance' => 250.0]);
    }

    public function test_financial_director_can_access_summary(): void
    {
        $fd = User::factory()->create();
        $fd->assignRole('FinancialDirector');

        $this->actingAs($fd)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertOk();
    }

    // -------------------------------------------------------
    // POST /comissoes/divida-cancelados/{user}/recovery
    // -------------------------------------------------------

    public function test_guest_cannot_recover(): void
    {
        $this->postJson(route('cancellation-debt.recover', $this->agent), ['amount' => 10])
            ->assertUnauthorized();
    }

    public function test_consultant_cannot_recover(): void
    {
        // RoleMiddleware redirects unauthorized roles rather than returning 403
        $this->actingAs($this->agent)
            ->postJson(route('cancellation-debt.recover', $this->agent), ['amount' => 10])
            ->assertRedirect();
    }

    public function test_recover_requires_amount(): void
    {
        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.recover', $this->agent), [])
            ->assertUnprocessable();
    }

    public function test_recover_rejects_amount_exceeding_debt(): void
    {
        // No ledger entries → balance is 0
        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.recover', $this->agent), ['amount' => 100])
            ->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    public function test_recover_creates_ledger_entry_and_reduces_balance(): void
    {
        CancellationDebtBalance::create([
            'user_id' => $this->agent->id,
            'entry_type' => 'debt_created',
            'amount' => 500.0,
            'balance_after' => 500.0,
            'description' => 'Initial debt',
        ]);

        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.recover', $this->agent), ['amount' => 200])
            ->assertOk()
            ->assertJson(['success' => true, 'debt_balance' => 300.0]);

        $this->assertSame(300.0, CancellationDebtBalance::latestBalanceFor($this->agent->id));

        $entry = CancellationDebtBalance::where('user_id', $this->agent->id)
            ->orderByDesc('id')
            ->first();

        $this->assertSame('manual_recovery', $entry->entry_type);
        $this->assertSame(-200.0, (float) $entry->amount);
        $this->assertSame(300.0, (float) $entry->balance_after);
        $this->assertSame($this->ceo->id, $entry->performed_by);
    }

    public function test_recover_exact_full_debt_reduces_balance_to_zero(): void
    {
        CancellationDebtBalance::create([
            'user_id' => $this->agent->id,
            'entry_type' => 'debt_created',
            'amount' => 100.0,
            'balance_after' => 100.0,
            'description' => 'Full debt',
        ]);

        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.recover', $this->agent), ['amount' => 100])
            ->assertOk()
            ->assertJson(['success' => true, 'debt_balance' => 0.0]);

        $this->assertSame(0.0, CancellationDebtBalance::latestBalanceFor($this->agent->id));
    }
}
