<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-151 — rvs:sync-policy-statuses.
 */
class SyncPolicyStatusesCommandTest extends TestCase
{
    use RefreshDatabase;

    private InsuranceType $type;
    private PolicyStatus $active;
    private PolicyStatus $cancelled;

    protected function setUp(): void
    {
        parent::setUp();
        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => $sector->id,
            'name' => 'Vida Teste',
            'slug' => 'vida-teste',
            'rv_code' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        $this->cancelled = PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);
    }

    private function makePolicy(string $number, bool $cancelled = false): Policy
    {
        return Policy::create([
            'number' => $number,
            'start_date' => '2026-01-01',
            'cancel_date' => $cancelled ? '2026-05-01' : null,
            'is_reactivated' => false,
            'base_api' => 300,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $cancelled ? $this->cancelled->id : $this->active->id,
            'user_id' => null,
        ]);
    }

    private function fileWith(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rvslist_') . '.txt';
        file_put_contents($path, $contents);

        return $path;
    }

    public function test_cancels_active_policy_and_stamps_cycle(): void
    {
        $policy = $this->makePolicy('07/111111');
        $file = $this->fileWith("Apólices anuladas\n07/111111 CLIENTE X 123,45\n");

        $this->artisan('rvs:sync-policy-statuses', ['file' => $file, '--cycle' => '7/2026'])
            ->assertExitCode(0);

        $policy->refresh();
        $this->assertNotNull($policy->cancel_date);
        $this->assertSame(2026, $policy->cancellation_cycle_year);
        $this->assertSame(7, $policy->cancellation_cycle_month);
        $this->assertSame($this->cancelled->id, $policy->policy_status_id);

        $this->assertDatabaseHas('policy_status_histories', [
            'policy_id' => $policy->id,
            'status' => 'cancelled',
            'notes' => 'Anulada — sincronização lista RVS',
        ]);
    }

    public function test_second_run_is_idempotent(): void
    {
        $policy = $this->makePolicy('07/111111');
        $file = $this->fileWith("07/111111\n");

        $this->artisan('rvs:sync-policy-statuses', ['file' => $file, '--cycle' => '7/2026'])->assertExitCode(0);
        $firstCancelDate = $policy->fresh()->cancel_date;

        $this->artisan('rvs:sync-policy-statuses', ['file' => $file, '--cycle' => '8/2026'])->assertExitCode(0);
        $policy->refresh();

        // Already cancelled → untouched: cycle stays the first run's, not overwritten.
        $this->assertEquals($firstCancelDate, $policy->cancel_date);
        $this->assertSame(7, $policy->cancellation_cycle_month);
        $this->assertSame(1, PolicyStatusHistory::where('policy_id', $policy->id)->where('status', 'cancelled')->count());
    }

    public function test_unknown_numbers_are_reported_and_not_created(): void
    {
        $file = $this->fileWith("07/222222\n07/333333\n");

        $this->artisan('rvs:sync-policy-statuses', ['file' => $file, '--cycle' => '7/2026'])
            ->expectsOutputToContain('2 desconhecidos (não constam da carteira — backlog)')
            ->assertExitCode(0);

        $this->assertSame(0, Policy::count());
    }

    public function test_without_complete_no_reactivation_happens(): void
    {
        $stillCancelled = $this->makePolicy('07/444444', cancelled: true);
        $file = $this->fileWith("07/111111\n"); // an unrelated number, not the cancelled one

        $this->artisan('rvs:sync-policy-statuses', ['file' => $file, '--cycle' => '7/2026'])
            ->assertExitCode(0);

        // Absent from the list but NOT reactivated without --complete.
        $this->assertNotNull($stillCancelled->fresh()->cancel_date);
    }

    public function test_complete_guard_aborts_on_too_many_reactivations(): void
    {
        // Six cancelled policies, none in the list → 6 candidates (> limit of 5).
        for ($i = 1; $i <= 6; $i++) {
            $this->makePolicy(sprintf('07/5000%02d', $i), cancelled: true);
        }
        // An unknown number keeps the parsed set non-empty without cancelling anything.
        $file = $this->fileWith("07/999999\n");

        $this->artisan('rvs:sync-policy-statuses', ['file' => $file, '--cycle' => '7/2026', '--complete' => true])
            ->assertExitCode(1);

        // Nothing reactivated because the guard tripped.
        $this->assertSame(6, Policy::whereNotNull('cancel_date')->count());
    }

    public function test_complete_reactivates_small_set(): void
    {
        // Ten cancelled; the list contains eight of them → two missing (20%, within guard).
        $numbers = [];
        for ($i = 1; $i <= 10; $i++) {
            $number = sprintf('07/7100%02d', $i);
            $numbers[] = $number;
            $this->makePolicy($number, cancelled: true);
        }
        // List omits the last two.
        $listed = array_slice($numbers, 0, 8);
        $file = $this->fileWith(implode("\n", $listed) . "\n");

        $this->artisan('rvs:sync-policy-statuses', ['file' => $file, '--cycle' => '7/2026', '--complete' => true])
            ->assertExitCode(0);

        $reactivated = Policy::whereNull('cancel_date')->pluck('number')->sort()->values()->all();
        $this->assertEqualsCanonicalizing(['07/710009', '07/710010'], $reactivated);
    }

    // ----- policies:backfill-status-history -----

    public function test_backfill_writes_synthetic_cancelled_row_for_legacy_data(): void
    {
        $legacy = $this->makePolicy('07/800001', cancelled: true); // cancel_date 2026-05-01, no history
        $this->assertSame(0, PolicyStatusHistory::where('policy_id', $legacy->id)->count());

        $this->artisan('policies:backfill-status-history')->assertExitCode(0);

        $this->assertDatabaseHas('policy_status_histories', [
            'policy_id' => $legacy->id,
            'status' => 'cancelled',
            'effective_date' => '2026-05-01',
            'notes' => 'Anulação registada retroativamente — histórico reconstruído',
        ]);
    }

    public function test_backfill_does_not_duplicate_existing_history(): void
    {
        $policy = $this->makePolicy('07/800002', cancelled: true);
        PolicyStatusHistory::create([
            'policy_id' => $policy->id,
            'status' => 'cancelled',
            'effective_date' => '2026-04-15',
            'changed_by' => null,
        ]);

        $this->artisan('policies:backfill-status-history')->assertExitCode(0);

        $this->assertSame(1, PolicyStatusHistory::where('policy_id', $policy->id)->where('status', 'cancelled')->count());
    }
}
