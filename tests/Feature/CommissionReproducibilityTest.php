<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\Commissions\CommissionSummary;
use App\Services\Commissions\CommissionToDBConverter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package EE — deterministic commission reproducibility.
 *
 * LF-100099: monthsPaidFromReceipts must honour an as-of cutoff so a closed
 *            month reproduces the value it had AT CLOSE, not what it is worth
 *            today (07/189367 read 1 at close, 3 once later receipts arrived).
 * LF-100100: restoring an excluded line must use the RECOMPUTED amount, not the
 *            stale stored total_commission (the transient March +€18,04).
 */
class CommissionReproducibilityTest extends TestCase
{
    use RefreshDatabase;

    protected InsuranceType $insuranceType;
    protected PolicyStatus $policyStatus;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'TeamDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        // The receipt-coverage boundary is memoised per process.
        BaseCommissionCalculator::forgetReceiptCoverage();

        $sector = BusinessSector::create(['name' => 'Seguros', 'slug' => 'seguros']);
        $this->insuranceType = InsuranceType::forceCreate([
            'business_sector_id' => $sector->id,
            'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VH',
        ]);
        $this->policyStatus = PolicyStatus::forceCreate(['name' => 'Ativa']);
    }

    private function makePolicy(?int $userId, string $start, string $number = 'POL-1'): Policy
    {
        return Policy::create([
            'number' => $number,
            'start_date' => $start,
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->insuranceType->id,
            'policy_status_id' => $this->policyStatus->id,
            'user_id' => $userId,
        ]);
    }

    private function addPaidReceipt(Policy $policy, string $paymentDate, string $from, string $to, string $receipt): void
    {
        PolicyPayment::create([
            'policy_id' => $policy->id,
            'receipt_number' => $receipt,
            'premium_total' => 100,
            'premium_commercial' => 100,
            'payment_status' => 'paid',
            'payment_date' => $paymentDate,
            'period_from' => $from,
            'period_to' => $to,
        ]);
    }

    // ---------------------------------------------------------------
    // LF-100099 — as-of cutoff on monthsPaidFromReceipts
    // ---------------------------------------------------------------

    public function test_months_paid_reproduces_close_value_and_does_not_drift(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole('Consultant');

        // Coverage anchor: an earlier paid receipt on an unrelated policy so the
        // test policy's whole life sits inside RVS import coverage.
        $anchor = $this->makePolicy($agent->id, '2024-01-01', 'ANCHOR');
        $this->addPaidReceipt($anchor, '2024-01-05', '2024-01-01', '2024-01-31', 'ANCHOR-1');

        // Test policy: three monthly receipts collected across Jan–Mar 2025.
        $policy = $this->makePolicy($agent->id, '2025-01-01', 'POL-1');
        $this->addPaidReceipt($policy, '2025-01-10', '2025-01-01', '2025-01-31', 'R1');
        // R2 is collected ON the last day of February: the cut-off is inclusive.
        $this->addPaidReceipt($policy, '2025-02-28', '2025-02-01', '2025-02-28', 'R2');
        $this->addPaidReceipt($policy, '2025-03-10', '2025-03-01', '2025-03-31', 'R3');

        // At the close of January only the first receipt existed → 1 month paid.
        $this->assertSame(
            1,
            BaseCommissionCalculator::monthsPaidFromReceipts($policy->fresh(), Carbon::parse('2025-01-31')),
            'A January close must count only receipts collected up to 31 Jan.'
        );

        // A receipt collected on the close date itself counts (<=, not <), both
        // with a date-only anchor and with the endOfMonth() the calculators pass.
        $this->assertSame(
            2,
            BaseCommissionCalculator::monthsPaidFromReceipts($policy->fresh(), Carbon::parse('2025-02-28')),
            'A receipt collected on the last day of the month belongs to that close.'
        );
        $this->assertSame(
            2,
            BaseCommissionCalculator::monthsPaidFromReceipts($policy->fresh(), Carbon::parse('2025-02-01')->endOfMonth()),
        );

        // At the close of March all three exist → 3. Same fixtures, different
        // anchor, different (correct) answer — this is reproducibility, not drift.
        $this->assertSame(
            3,
            BaseCommissionCalculator::monthsPaidFromReceipts($policy->fresh(), Carbon::parse('2025-03-31')),
        );

        // The clawback path goes through monthsCompletedForCancellation(), whose
        // fallback date is the close of the commission month: it must pass that
        // date on as the cut-off, or the fix above is dead code on the path that
        // actually moves money (the "H1" of PR #208).
        $this->assertSame(
            1,
            BaseCommissionCalculator::monthsCompletedForCancellation($policy->fresh(), Carbon::parse('2025-01-31')),
            'The clawback path must honour the as-of cut-off too.'
        );

        // Unbounded (no as-of) counts everything — the pre-fix behaviour that
        // made a regenerated January silently read 3 instead of its close value 1.
        $this->assertSame(
            3,
            BaseCommissionCalculator::monthsPaidFromReceipts($policy->fresh(), null),
        );
    }

    // ---------------------------------------------------------------
    // LF-100100 — excluded-line restore uses recomputed, not stored
    // ---------------------------------------------------------------

    public function test_excluded_line_adjustment_uses_recomputed_amount_not_stored(): void
    {
        $summary = new CommissionSummary(3, 2025);
        // The fresh generation values THIS policy at €54,11.
        $summary->getPersonal()->addActivePolicy([
            'policy' => (object) ['number' => 'MARCH-1'],
            'total_commission' => 54.11,
        ]);

        $preservedExclusions = [
            ['policy_number' => 'MARCH-1', 'type' => 'P', 'status' => 'A'],
        ];

        $sum = new ReflectionMethod(CommissionToDBConverter::class, 'sumRecomputedExclusions');
        $sum->setAccessible(true);

        $recomputed = $sum->invoke(null, $summary, $preservedExclusions, 'A');

        // The stale stored value was €72,15; the fix must use €54,11 so the
        // adjustment is already correct on the FIRST generation (no +€18,04).
        $this->assertSame(54.11, $recomputed);
        $this->assertNotSame(72.15, $recomputed);

        // A different status the exclusion does not belong to contributes nothing.
        $this->assertSame(0.0, $sum->invoke(null, $summary, $preservedExclusions, 'C'));
    }

    public function test_recomputed_exclusion_returns_zero_when_policy_absent_from_generation(): void
    {
        // Excluding a policy that no longer appears this cycle must move totals
        // by nothing — the old code would have used the stale stored amount.
        $summary = new CommissionSummary(3, 2025);
        $preservedExclusions = [
            ['policy_number' => 'GONE', 'type' => 'P', 'status' => 'A'],
        ];

        $sum = new ReflectionMethod(CommissionToDBConverter::class, 'sumRecomputedExclusions');
        $sum->setAccessible(true);

        $this->assertSame(0.0, $sum->invoke(null, $summary, $preservedExclusions, 'A'));
    }

    // ---------------------------------------------------------------
    // LF-100100 / adversarial B1 — real regenerate-TWICE, end to end.
    // A month whose summary holds the SAME policy twice in Team/Cancelled, with
    // exactly one row excluded, must (a) adjust by ONE row not two, and (b)
    // produce byte-identical `commissions` rows on every regeneration.
    // ---------------------------------------------------------------

    public function test_regenerating_month_with_duplicate_excluded_policy_is_stable_and_correct(): void
    {
        CommissionStatus::forceCreate(['slug' => 'pending-receipt', 'name' => 'Pendente']);

        $director = User::factory()->create();
        $director->assignRole('TeamDirector'); // so Team ('T') rows are persisted

        $policy = $this->makePolicy($director->id, '2025-06-01', '07/189367');

        // The fresh generation always yields the SAME summary: 07/189367 appears
        // TWICE in Team/Cancelled at €72,15 each; base gross €306,97, refund €144,30.
        $freshSummary = function () use ($policy): CommissionSummary {
            $s = new CommissionSummary(3, 2026);
            $s->total_api = 1000;
            $s->gross_commission = 306.97;
            $s->commission_refund_total = 144.30;
            $s->net_amount = 306.97;
            foreach ([0, 1] as $_) {
                $s->getTeam()->addCancelledPolicy([
                    'policy' => $policy,
                    'total_api' => 500,
                    'total_commission' => 72.15,
                    'months_paid' => 6,
                ]);
            }
            return $s;
        };

        // Gen 1 — no exclusions yet. Stored gross is the base €306,97.
        CommissionToDBConverter::saveToDatabase($freshSummary(), $director->id);
        $gen1 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        $this->assertEqualsWithDelta(306.97, (float) $gen1->gross_commission, 0.001);

        // The FD excludes ONE of the two identical cancelled rows.
        $rows = CommissionPolicy::where('commission_id', $gen1->id)
            ->where('type', 'T')->where('status', 'C')->where('policy_number', '07/189367')->get();
        $this->assertCount(2, $rows, 'Both duplicate cancelled rows must have persisted.');
        $rows->first()->update(['excluded_at' => now(), 'excluded_by' => $director->id, 'exclusion_reason' => 'teste']);

        // Gen 2 — the excluded row is restored using its RECOMPUTED €72,15 (one
        // row), not €144,30 (both). Correct gross €379,12, refund €72,15.
        CommissionToDBConverter::saveToDatabase($freshSummary(), $director->id);
        $gen2 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        $this->assertEqualsWithDelta(379.12, (float) $gen2->gross_commission, 0.001, 'B1: must add back ONE €72,15 row, not two.');
        $this->assertEqualsWithDelta(72.15, (float) $gen2->commission_refund_total, 0.001, 'refund must not collapse to 0.');
        $this->assertNotEqualsWithDelta(451.27, (float) $gen2->gross_commission, 0.001, 'the double-counted value must never appear.');
        $this->assertSame(1, CommissionPolicy::where('commission_id', $gen2->id)->whereNotNull('excluded_at')->count());

        // Gen 3 — regenerating again is idempotent: byte-identical to gen 2.
        CommissionToDBConverter::saveToDatabase($freshSummary(), $director->id);
        $gen3 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();

        foreach (['gross_commission', 'commission_refund_total', 'net_amount', 'retention_fund', 'total_api'] as $col) {
            $this->assertEqualsWithDelta((float) $gen2->$col, (float) $gen3->$col, 0.001, "Column {$col} must be identical across regenerations.");
        }
    }

    // ---------------------------------------------------------------
    // LF-100100 end to end — the March +€18,04 artifact.
    // The excluded row was stored at €72,15 by the previous generation; the
    // new generation values the same policy at €54,11. The restore must use
    // €54,11 on the FIRST regeneration, not the stale €72,15.
    // ---------------------------------------------------------------

    public function test_first_regeneration_after_a_value_change_uses_the_fresh_amount(): void
    {
        CommissionStatus::forceCreate(['slug' => 'pending-receipt', 'name' => 'Pendente']);

        $director = User::factory()->create();
        $director->assignRole('TeamDirector');
        $policy = $this->makePolicy($director->id, '2025-06-01', '07/555001');

        $summaryWith = function (float $refund) use ($policy): CommissionSummary {
            $s = new CommissionSummary(3, 2026);
            $s->total_api = 1000;
            $s->gross_commission = round(400 - $refund, 2);
            $s->commission_refund_total = $refund;
            $s->net_amount = round(400 - $refund, 2);
            $s->getTeam()->addCancelledPolicy([
                'policy' => $policy,
                'total_api' => 500,
                'total_commission' => $refund,
                'months_paid' => 3,
            ]);
            return $s;
        };

        CommissionToDBConverter::saveToDatabase($summaryWith(72.15), $director->id);
        $gen1 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        $this->assertEqualsWithDelta(327.85, (float) $gen1->gross_commission, 0.001);
        CommissionPolicy::where('commission_id', $gen1->id)->where('status', 'C')->firstOrFail()
            ->update(['excluded_at' => now(), 'excluded_by' => $director->id, 'exclusion_reason' => 'teste']);

        // The recompute now says €54,11. Gross before exclusion = 400 − 54,11 =
        // 345,89; the excluded refund is added back → 400,00 exactly. With the
        // stale €72,15 it would be 418,04 (the +€18,04).
        CommissionToDBConverter::saveToDatabase($summaryWith(54.11), $director->id);
        $gen2 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        $this->assertEqualsWithDelta(400.00, (float) $gen2->gross_commission, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $gen2->commission_refund_total, 0.001);

        // A second regeneration gives the same result.
        CommissionToDBConverter::saveToDatabase($summaryWith(54.11), $director->id);
        $gen3 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        $this->assertEqualsWithDelta((float) $gen2->gross_commission, (float) $gen3->gross_commission, 0.001);
        $this->assertEqualsWithDelta((float) $gen2->net_amount, (float) $gen3->net_amount, 0.001);
    }

    public function test_both_duplicate_rows_excluded_stay_excluded_across_regenerations(): void
    {
        CommissionStatus::forceCreate(['slug' => 'pending-receipt', 'name' => 'Pendente']);

        $director = User::factory()->create();
        $director->assignRole('TeamDirector');
        $policy = $this->makePolicy($director->id, '2025-06-01', '07/189368');

        $fresh = function () use ($policy): CommissionSummary {
            $s = new CommissionSummary(3, 2026);
            $s->total_api = 1000;
            $s->gross_commission = 306.97;
            $s->commission_refund_total = 144.30;
            $s->net_amount = 306.97;
            foreach ([0, 1] as $_) {
                $s->getTeam()->addCancelledPolicy(['policy' => $policy, 'total_api' => 500, 'total_commission' => 72.15, 'months_paid' => 6]);
            }
            return $s;
        };

        CommissionToDBConverter::saveToDatabase($fresh(), $director->id);
        $gen1 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        CommissionPolicy::where('commission_id', $gen1->id)->where('status', 'C')->get()
            ->each(fn ($r) => $r->update(['excluded_at' => now(), 'excluded_by' => $director->id, 'exclusion_reason' => 'teste']));

        foreach ([1, 2] as $round) {
            CommissionToDBConverter::saveToDatabase($fresh(), $director->id);
            $gen = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
            // Âncora: as duas devoluções repostas → 306,97 + 144,30.
            $this->assertEqualsWithDelta(451.27, (float) $gen->gross_commission, 0.001, "regeneração {$round}");
            $this->assertSame(2, CommissionPolicy::where('commission_id', $gen->id)->whereNotNull('excluded_at')->count(),
                "regeneração {$round}: as duas exclusões têm de sobreviver");
        }
    }

    public function test_an_excluded_refund_does_not_leave_a_cancellation_debt_behind(): void
    {
        CommissionStatus::forceCreate(['slug' => 'pending-receipt', 'name' => 'Pendente']);

        $director = User::factory()->create();
        $director->assignRole('TeamDirector');
        $policy = $this->makePolicy($director->id, '2025-06-01', '07/555002');

        // What the generator hands over: base €87,11, refund €132,28 → gross
        // −€45,17, net 0 and €45,17 of debt (the dev March case, user 14).
        $fresh = function () use ($policy): CommissionSummary {
            $s = new CommissionSummary(3, 2026);
            $s->total_api = 1000;
            $s->gross_commission = -45.17;
            $s->commission_refund_total = 132.28;
            $s->net_amount = 0.0;
            $s->cancellation_debt_created = 45.17;
            $s->getPersonal()->addCancelledPolicy(['policy' => $policy, 'total_api' => 500, 'total_commission' => 132.28, 'months_paid' => 1]);
            return $s;
        };

        // Anchor: without an exclusion the debt is real and lands on the ledger.
        CommissionToDBConverter::saveToDatabase($fresh(), $director->id);
        $gen1 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        $this->assertEqualsWithDelta(45.17, (float) $gen1->cancellation_debt_created, 0.001);
        $this->assertSame(1, \App\Models\CancellationDebtBalance::where('user_id', $director->id)->where('entry_type', 'debt_created')->count());

        CommissionPolicy::where('commission_id', $gen1->id)->where('status', 'C')->firstOrFail()
            ->update(['excluded_at' => now(), 'excluded_by' => $director->id, 'exclusion_reason' => 'teste']);

        CommissionToDBConverter::saveToDatabase($fresh(), $director->id);
        $gen2 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        $this->assertEqualsWithDelta(87.11, (float) $gen2->gross_commission, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $gen2->cancellation_debt_created, 0.001,
            'a refund the FD excluded must not create debt');
        $this->assertSame(0, \App\Models\CancellationDebtBalance::where('user_id', $director->id)->where('entry_type', 'debt_created')->count());
    }

    public function test_excluding_one_of_two_duplicate_rows_with_different_amounts_keeps_that_row(): void
    {
        CommissionStatus::forceCreate(['slug' => 'pending-receipt', 'name' => 'Pendente']);

        $agent = User::factory()->create();
        $agent->assignRole('Consultant');
        $policy = $this->makePolicy($agent->id, '2025-06-01', '07/555003');

        // The same policy twice in Personal/Active: €5,00 and €30,00 (e.g. the
        // normal row and a reactivation catch-up). Gross with both = €35,00.
        $fresh = function () use ($policy): CommissionSummary {
            $s = new CommissionSummary(3, 2026);
            $s->total_api = 1000;
            $s->gross_commission = 35.00;
            $s->net_amount = 35.00;
            $s->getPersonal()->addActivePolicy(['policy' => $policy, 'total_api' => 100, 'total_commission' => 5.00]);
            $s->getPersonal()->addActivePolicy(['policy' => $policy, 'total_api' => 100, 'total_commission' => 30.00]);
            return $s;
        };

        CommissionToDBConverter::saveToDatabase($fresh(), $agent->id);
        $gen1 = Commission::where('user_id', $agent->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        CommissionPolicy::where('commission_id', $gen1->id)->where('total_commission', 30.00)->firstOrFail()
            ->update(['excluded_at' => now(), 'excluded_by' => $agent->id, 'exclusion_reason' => 'teste']);

        foreach ([1, 2] as $round) {
            CommissionToDBConverter::saveToDatabase($fresh(), $agent->id);
            $gen = Commission::where('user_id', $agent->id)->where('month', 3)->where('year', 2026)->firstOrFail();
            $this->assertEqualsWithDelta(5.00, (float) $gen->gross_commission, 0.001, "regeneração {$round}: sai o de 30 €, fica o de 5 €");
            $excluded = CommissionPolicy::where('commission_id', $gen->id)->whereNotNull('excluded_at')->get();
            $this->assertCount(1, $excluded);
            $this->assertEqualsWithDelta(30.00, (float) $excluded[0]->total_commission, 0.001, "regeneração {$round}: a exclusão volta à linha de 30 €");
        }
    }

    public function test_a_zero_refund_row_that_is_never_saved_does_not_hide_the_excluded_one(): void
    {
        CommissionStatus::forceCreate(['slug' => 'pending-receipt', 'name' => 'Pendente']);

        $director = User::factory()->create();
        $director->assignRole('TeamDirector');
        $policy = $this->makePolicy($director->id, '2025-06-01', '07/555004');

        // Team/Cancelled holds the policy twice: €0 (not saved) and €50.
        $fresh = function () use ($policy): CommissionSummary {
            $s = new CommissionSummary(3, 2026);
            $s->total_api = 1000;
            $s->gross_commission = 350.00;
            $s->commission_refund_total = 50.00;
            $s->net_amount = 350.00;
            $s->getTeam()->addCancelledPolicy(['policy' => $policy, 'total_api' => 100, 'total_commission' => 0.0, 'months_paid' => 12]);
            $s->getTeam()->addCancelledPolicy(['policy' => $policy, 'total_api' => 100, 'total_commission' => 50.00, 'months_paid' => 6]);
            return $s;
        };

        CommissionToDBConverter::saveToDatabase($fresh(), $director->id);
        $gen1 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        $saved = CommissionPolicy::where('commission_id', $gen1->id)->where('status', 'C')->get();
        $this->assertCount(1, $saved, 'the €0 row is not saved');
        $saved[0]->update(['excluded_at' => now(), 'excluded_by' => $director->id, 'exclusion_reason' => 'teste']);

        CommissionToDBConverter::saveToDatabase($fresh(), $director->id);
        $gen2 = Commission::where('user_id', $director->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        $this->assertEqualsWithDelta(400.00, (float) $gen2->gross_commission, 0.001, 'the excluded €50 refund is added back');
    }

    public function test_equal_old_amounts_keep_the_exclusion_on_its_own_row_when_only_it_changes(): void
    {
        CommissionStatus::forceCreate(['slug' => 'pending-receipt', 'name' => 'Pendente']);

        $agent = User::factory()->create();
        $agent->assignRole('Consultant');
        $policy = $this->makePolicy($agent->id, '2025-06-01', '07/555006');

        $summary = function (array $amounts) use ($policy): CommissionSummary {
            $s = new CommissionSummary(3, 2026);
            $s->total_api = 1000;
            $s->gross_commission = array_sum($amounts);
            $s->net_amount = array_sum($amounts);
            foreach ($amounts as $a) {
                $s->getPersonal()->addActivePolicy(['policy' => $policy, 'total_api' => 100, 'total_commission' => $a]);
            }
            return $s;
        };

        // The real shape (07/189367): the same policy twice at €72,15. The DF
        // excludes the SECOND row; the next generation revalues only that one.
        // Matching by the old amount would pick the first row (also €72,15) and
        // pay the excluded one — the reason the value preference was reverted.
        CommissionToDBConverter::saveToDatabase($summary([72.15, 72.15]), $agent->id);
        $gen1 = Commission::where('user_id', $agent->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        CommissionPolicy::where('commission_id', $gen1->id)->orderBy('id')->skip(1)->firstOrFail()
            ->update(['excluded_at' => now(), 'excluded_by' => $agent->id, 'exclusion_reason' => 'teste']);

        CommissionToDBConverter::saveToDatabase($summary([72.15, 54.11]), $agent->id);
        $gen2 = Commission::where('user_id', $agent->id)->where('month', 3)->where('year', 2026)->firstOrFail();
        $this->assertEqualsWithDelta(72.15, (float) $gen2->gross_commission, 0.001);
        $rows = CommissionPolicy::where('commission_id', $gen2->id)->orderBy('id')->get()
            ->map(fn ($r) => [(float) $r->total_commission, $r->excluded_at !== null])->all();
        $this->assertSame([[72.15, false], [54.11, true]], $rows);
    }
}
