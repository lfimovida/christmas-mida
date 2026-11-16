<?php

namespace Tests\Feature;

use App\Models\Policy;
use App\Services\Commissions\BaseCommissionCalculator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100928 (audit round 5) — the date-arithmetic fallback of
 * monthsCompletedForCancellation(), the number of first-year months a client
 * paid on a cancelled policy. The clawback is annual × (12 - months) / 12, so
 * each boundary here moves money: one month off is 1/12 of a year's commission.
 *
 * No paid receipt exists in these tests, so the receipt path returns null and
 * the date arithmetic decides (the path for policies older than the RVS
 * imports). Each test was seen failing with its mutant applied (card).
 */
class CancellationMonthsCompletedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        BaseCommissionCalculator::forgetReceiptCoverage();
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        BaseCommissionCalculator::forgetReceiptCoverage();
        parent::tearDown();
    }

    private function policy(?string $start, ?string $cancel): Policy
    {
        return new Policy(['start_date' => $start, 'cancel_date' => $cancel]);
    }

    private function months(?string $start, ?string $cancel, ?string $fallback = null): int
    {
        return BaseCommissionCalculator::monthsCompletedForCancellation(
            $this->policy($start, $cancel),
            $fallback ? Carbon::parse($fallback) : null,
        );
    }

    /** C1: an RVS import without start_date keeps the historical floor of one paid month (11/12 back, not 12/12). */
    public function test_policy_without_start_date_counts_one_paid_month(): void
    {
        $this->assertSame(1, $this->months(null, '2025-05-10'));
        $this->assertSame(1, $this->months(null, null, '2025-05-31'));
    }

    /** C2: a full first year is 12 months, and longer lives stay capped at 12 (nothing left to claw back). */
    public function test_a_completed_first_year_counts_twelve_months(): void
    {
        $this->assertSame(12, $this->months('2024-03-01', '2025-03-01'));
        $this->assertSame(12, $this->months('2024-03-01', '2025-09-20'));
        $this->assertSame(11, $this->months('2024-03-01', '2025-02-28'));
    }

    /** C4: a partly-run month does not count as paid (Carbon 3 returns fractional months; floor, not round up). */
    public function test_a_partial_month_is_not_counted(): void
    {
        // 15/01 → 10/04 is 2.8 months: two paid, ten clawed back.
        $this->assertSame(2, $this->months('2025-01-15', '2025-04-10'));
        // 15/01 → 15/04 is exactly three.
        $this->assertSame(3, $this->months('2025-01-15', '2025-04-15'));
    }

    /** C3 (t41 review): a cancellation inside the first month still credits one paid month, so 11/12 comes back, never 12/12. */
    public function test_a_first_month_cancellation_credits_one_month(): void
    {
        $this->assertSame(1, $this->months('2025-01-15', '2025-01-20'));
        $this->assertSame(1, $this->months('2025-01-15', '2025-01-15'));
    }

    /** C5: with no cancel_date the close of the commission month is the cut-off, not today. */
    public function test_without_cancel_date_the_commission_month_close_is_the_cut_off(): void
    {
        $this->assertSame(3, $this->months('2025-01-01', null, '2025-04-30'));
        // And with no fallback either, today (frozen 15/06/2026) decides.
        $this->assertSame(12, $this->months('2025-01-01', null));
        $this->assertSame(4, $this->months('2026-02-01', null));
    }

    /** C7: a recorded cancel_date wins over the commission-month close (a cancellation regenerated months later keeps its count). */
    public function test_a_recorded_cancel_date_wins_over_the_fallback(): void
    {
        $this->assertSame(2, $this->months('2025-01-01', '2025-03-10', '2025-09-30'));
        $this->assertSame(2, $this->months('2025-01-01', '2025-03-10'));
    }
}
