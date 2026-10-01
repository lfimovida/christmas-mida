<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\Supervision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package EE — read-only detection sweeps (LF-100117, LF-100097).
 * These commands COUNT precisely and never mutate; the tests pin the counts so
 * the eventual (sign-off-gated) data operations have a verified baseline.
 */
class CommissionSweepCommandsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'Coordinator', 'TeamDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    // ---------------------------------------------------------------
    // LF-100117 — orphan supervisor links
    // ---------------------------------------------------------------

    public function test_sweep_counts_only_consultant_supervisors(): void
    {
        // A demoted leader — now a Consultant — still supervising two people.
        $demoted = User::factory()->create();
        $demoted->assignRole('Consultant');
        $subA = User::factory()->create();
        $subB = User::factory()->create();
        Supervision::create(['user_id' => $subA->id, 'supervisor_id' => $demoted->id, 'start_date' => '2025-01-01']);
        Supervision::create(['user_id' => $subB->id, 'supervisor_id' => $demoted->id, 'start_date' => '2025-01-01']);

        // A legitimate TeamDirector supervising someone — must NOT be flagged.
        $leader = User::factory()->create();
        $leader->assignRole('TeamDirector');
        $subC = User::factory()->create();
        Supervision::create(['user_id' => $subC->id, 'supervisor_id' => $leader->id, 'start_date' => '2025-01-01']);

        Artisan::call('commissions:sweep-orphan-supervisors', ['--json' => true]);
        $out = json_decode(Artisan::output(), true);

        $this->assertSame(1, $out['orphan_supervisor_count']);
        $this->assertSame(2, $out['affected_subordinate_count']);
        $this->assertSame($demoted->id, $out['orphans'][0]['supervisor_id']);
        $this->assertSame(2, $out['orphans'][0]['active_supervision_links']);
    }

    public function test_sweep_reports_nothing_when_clean(): void
    {
        $leader = User::factory()->create();
        $leader->assignRole('Coordinator');
        $sub = User::factory()->create();
        Supervision::create(['user_id' => $sub->id, 'supervisor_id' => $leader->id, 'start_date' => '2025-01-01']);

        Artisan::call('commissions:sweep-orphan-supervisors', ['--json' => true]);
        $out = json_decode(Artisan::output(), true);

        $this->assertSame(0, $out['orphan_supervisor_count']);
        $this->assertSame(0, $out['affected_subordinate_count']);
    }

    // ---------------------------------------------------------------
    // LF-100097 — cancelled policies with no cancelled PolicyPayment
    // ---------------------------------------------------------------

    public function test_detect_missing_cancellations_counts_both_categories(): void
    {
        $sector = BusinessSector::create(['name' => 'Seguros', 'slug' => 'seguros']);
        $type = InsuranceType::forceCreate([
            'business_sector_id' => $sector->id,
            'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VH',
        ]);
        $status = PolicyStatus::forceCreate(['name' => 'Ativa']);

        $mk = function (string $number, array $attrs) use ($type, $status): Policy {
            return Policy::create(array_merge([
                'number' => $number,
                'start_date' => '2025-01-01',
                'base_api' => 100,
                'complementary_api' => 0,
                'taxpayer_number' => '123456789',
                'insurance_type_id' => $type->id,
                'policy_status_id' => $status->id,
            ], $attrs));
        };

        // Category A — staged into a cancellation cycle, no cancelled receipt.
        $a = $mk('CAT-A', ['cancellation_cycle_year' => 2025, 'cancellation_cycle_month' => 3]);
        PolicyPayment::create(['policy_id' => $a->id, 'receipt_number' => 'A-PAID', 'premium_total' => 100, 'payment_status' => 'paid', 'payment_date' => '2025-01-10']);

        // Staged AND has a cancelled receipt — correctly handled, not counted.
        $ok = $mk('OK', ['cancellation_cycle_year' => 2025, 'cancellation_cycle_month' => 3]);
        PolicyPayment::create(['policy_id' => $ok->id, 'receipt_number' => 'OK-CANC', 'premium_total' => 100, 'payment_status' => 'cancelled', 'payment_date' => '2025-03-10']);

        // Category B (ACTIONABLE) — cancel_date set within the first year, never
        // staged, no cancelled receipt, but commission WAS paid (a paid receipt).
        $b = $mk('CAT-B', ['start_date' => '2024-06-01', 'cancel_date' => '2024-12-15']);
        PolicyPayment::create(['policy_id' => $b->id, 'receipt_number' => 'B-PAID', 'premium_total' => 100, 'payment_status' => 'paid', 'payment_date' => '2024-06-10']);

        // Category B non-actionable — cancelled AFTER the first year → no clawback,
        // must NOT be counted (MED M3 first-year filter).
        $bOld = $mk('CAT-B-OLD', ['start_date' => '2023-01-01', 'cancel_date' => '2024-06-01']);
        PolicyPayment::create(['policy_id' => $bOld->id, 'receipt_number' => 'BOLD-PAID', 'premium_total' => 100, 'payment_status' => 'paid', 'payment_date' => '2023-01-10']);

        // Category B non-actionable — first-year cancel but NEVER paid commission
        // (no paid receipt) → nothing to claw back, must NOT be counted.
        $mk('CAT-B-UNPAID', ['start_date' => '2024-06-01', 'cancel_date' => '2024-12-15']);

        Artisan::call('commissions:detect-missing-cancellations', ['--json' => true]);
        $out = json_decode(Artisan::output(), true);

        $this->assertSame(1, $out['staged_no_cancelled_receipt']);
        $this->assertSame(1, $out['cancelled_unstaged_no_receipt']);
        $this->assertSame(2, $out['total']);
    }
}
