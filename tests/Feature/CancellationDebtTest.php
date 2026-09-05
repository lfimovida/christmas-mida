<?php

namespace Tests\Feature;

use App\Models\CancellationDebtBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\Concerns\SeedsAForeignTenant;
use Tests\TestCase;

class CancellationDebtTest extends TestCase
{
    use RefreshDatabase;
    use SeedsAForeignTenant;

    protected User $ceo;
    protected User $agent;

    /** The other team's user, who owns ledger rows of his own. */
    protected User $foreignUser;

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

        // A SECOND user with ledger rows, seeded FIRST so his ids are the low
        // ones (LF-100150). Everything below already asserted exact euro
        // figures; with only one user in cancellation_debt_balances those
        // assertions held identically whether or not latestBalanceFor() and
        // recalculateBalancesFor() filtered by user_id at all — dropping
        // `where('user_id', $userId)` from either was a surviving mutation.
        // With these rows present, an unfiltered latestBalanceFor() returns
        // 4242.0 and an unfiltered recalculate() rewrites this man's chain.
        $this->foreignUser = $this->foreignUser();
        $this->foreignDebtLedger($this->foreignUser);
    }

    /**
     * The foreign ledger is untouched by anything the tests below do — asserted
     * directly rather than only implied, so the day a query loses its user_id
     * filter this fails by name.
     */
    private function assertForeignLedgerIntact(): void
    {
        $this->assertSame(
            self::FOREIGN_DEBT_AMOUNT,
            CancellationDebtBalance::latestBalanceFor($this->foreignUser->id),
            'the other user\'s running balance must not move'
        );

        $rows = CancellationDebtBalance::where('user_id', $this->foreignUser->id)
            ->orderBy('id')->pluck('balance_after')->map(fn ($v) => (float) $v)->all();

        $this->assertSame([1000.0, self::FOREIGN_DEBT_AMOUNT], $rows);
    }

    // -------------------------------------------------------
    // CancellationDebtBalance model unit tests
    // -------------------------------------------------------

    /**
     * "No entries" now means "no entries OF HIS" — the table is not empty, it
     * holds another user's 4242. This is the cheapest possible statement of the
     * `where('user_id', $userId)` in latestBalanceFor().
     */
    public function test_latest_balance_returns_zero_when_no_entries(): void
    {
        $this->assertSame(0.0, CancellationDebtBalance::latestBalanceFor($this->agent->id));
        $this->assertSame(0.0, CancellationDebtBalance::totalDebtFor($this->agent->id));
        $this->assertForeignLedgerIntact();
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

        // recalculateBalancesFor is a WRITE. Unscoped it would fold the other
        // user's 4242 into this chain and rewrite his rows on the way past.
        $this->assertForeignLedgerIntact();
    }

    /**
     * The direct statement of the same rule: a recalculation ordered for one
     * user must not read, and must not write, another user's ledger.
     */
    public function test_recalculate_is_scoped_to_the_user_it_was_asked_about(): void
    {
        CancellationDebtBalance::create([
            'user_id' => $this->agent->id,
            'entry_type' => 'debt_created',
            'amount' => 200.0,
            'balance_after' => 1.0, // wrong on purpose
            'description' => 'Entry of the agent under test',
        ]);

        CancellationDebtBalance::recalculateBalancesFor($this->agent->id);

        // Only his own row was corrected...
        $this->assertSame(200.0, CancellationDebtBalance::latestBalanceFor($this->agent->id));
        // ...and the other user's chain is byte-for-byte what it was.
        $this->assertForeignLedgerIntact();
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
        $this->actingAs($this->agent)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertForbidden();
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
        $this->actingAs($this->agent)
            ->postJson(route('cancellation-debt.recover', $this->agent), ['amount' => 10])
            ->assertForbidden();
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
