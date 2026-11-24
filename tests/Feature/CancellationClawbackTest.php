<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionSetting;
use App\Models\CommissionSettingAudit;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\Commissions\CommissionToDBConverter;
use App\Services\Commissions\ConsultantCommission;
use App\Services\Commissions\JuniorDistrictDirectorCommission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-273 / LF-179 — how cancellations feed "comissões a devolver".
 *
 * Two rules are pinned here, both of which the calculators used to break:
 *
 *  1. A first-year cancellation claws back only the UNPAID months of the annual
 *     period, and EVERY level of the hierarchy devolves that same fraction of
 *     what it received. The hierarchy path used to hardcode a full 12 months,
 *     so a district director returned a whole year of commission for a policy
 *     the client had paid ten months of.
 *
 *  2. A carteira (12+ month) cancellation is NOT clawed back at all — the agent
 *     simply stops receiving from it. LF-179: "cancelado de carteira do Luís
 *     está a ser retirado e contabilizado em saldo negativo e ele só deixa de
 *     receber."
 */
class CancellationClawbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'JuniorDistrictDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);

        // Each test builds its own receipts; the coverage boundary is memoised
        // per process, so it must not leak between them.
        BaseCommissionCalculator::forgetReceiptCoverage();
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** A rappel-ineligible life product, so the bonus clawback stays out of the arithmetic. */
    private function makeInsuranceType(): InsuranceType
    {
        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);

        return InsuranceType::forceCreate([
            'business_sector_id' => $sector->id,
            'name' => 'Vida Habitação',
            'slug' => 'home-life',
            'rv_code' => 'VH',
            'acronym' => 'VH',
        ]);
    }

    /**
     * A policy of $owner cancelled inside the $cycleMonth/$cycleYear commission
     * cycle, carrying $monthsPaid paid receipts plus the cancelled one the
     * calculators key off.
     */
    private function makeCancelledPolicy(
        User $owner,
        InsuranceType $type,
        string $startDate,
        string $cancelDate,
        int $cycleMonth,
        int $cycleYear,
        float $baseApi,
        int $monthsPaid
    ): Policy {
        $activeStatus = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        $policy = Policy::create([
            'number' => '07/' . fake()->unique()->numberBetween(100000, 999999),
            'start_date' => $startDate,
            'cancel_date' => $cancelDate,
            'cancellation_cycle_month' => $cycleMonth,
            'cancellation_cycle_year' => $cycleYear,
            'is_reactivated' => false,
            'base_api' => $baseApi,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id,
            'policy_status_id' => $activeStatus->id,
            'user_id' => $owner->id,
        ]);

        // One paid monthly receipt per completed month — this is what
        // monthsPaidFromReceipts() counts.
        for ($i = 0; $i < $monthsPaid; $i++) {
            $from = \Carbon\Carbon::parse($startDate)->addMonthsNoOverflow($i);
            PolicyPayment::create([
                'policy_id' => $policy->id,
                'receipt_number' => 'R' . $policy->id . '-' . $i,
                'payment_status' => 'paid',
                'premium_total' => round($baseApi / 12, 2),
                'premium_commercial' => round($baseApi / 12, 2),
                'period_from' => $from->toDateString(),
                'period_to' => $from->copy()->addMonthNoOverflow()->subDay()->toDateString(),
                'payment_date' => $from->toDateString(),
            ]);
        }

        // The cancelled receipt that puts the policy into the cycle's clawback set.
        PolicyPayment::create([
            'policy_id' => $policy->id,
            'receipt_number' => 'R' . $policy->id . '-C',
            'payment_status' => 'cancelled',
            'premium_total' => round($baseApi / 12, 2),
            'premium_commercial' => round($baseApi / 12, 2),
            'period_from' => $cancelDate,
            'period_to' => $cancelDate,
            'due_date' => $cancelDate,
        ]);

        return $policy;
    }

    // -------------------------------------------------------
    // LF-273 — the hierarchy devolves the same fraction as the producer
    // -------------------------------------------------------

    public function test_hierarchy_claws_back_only_the_unpaid_months(): void
    {
        $consultant = $this->makeUser('Consultant');
        $director = $this->makeUser('JuniorDistrictDirector');
        $consultant->supervisor_id = $director->id;
        $consultant->save();

        $type = $this->makeInsuranceType();

        // 1200€ of API, 10 of 12 months paid → only 2/12 of the year is devolved.
        $this->makeCancelledPolicy($consultant, $type, '2025-05-01', '2026-03-30', 4, 2026, 1200.0, 10);

        $consultantSummary = (new ConsultantCommission($consultant, 4, 2026))->calculate();
        $directorSummary = (new JuniorDistrictDirectorCommission($director, 4, 2026))->calculate();

        // Consultant: first-year 12% of 1200 = 144€/year, 2 unpaid months → 24€.
        $this->assertEqualsWithDelta(
            24.00,
            $consultantSummary->getPersonal()->commission_refund,
            0.01,
            'The producer devolves 2/12 of the annual first-year commission'
        );

        // Director: global 6% of 1200 = 72€/year, same 2 unpaid months → 12€.
        // Before the fix this was the full 72€.
        $this->assertEqualsWithDelta(
            12.00,
            $directorSummary->getTeam()->commission_refund,
            0.01,
            'The hierarchy devolves the SAME fraction, at its own rate — not the full year'
        );
    }

    public function test_hierarchy_cancelled_row_records_the_months_the_client_paid(): void
    {
        $consultant = $this->makeUser('Consultant');
        $director = $this->makeUser('JuniorDistrictDirector');
        $consultant->supervisor_id = $director->id;
        $consultant->save();

        $type = $this->makeInsuranceType();
        $this->makeCancelledPolicy($consultant, $type, '2025-05-01', '2026-03-30', 4, 2026, 1200.0, 10);

        $directorSummary = (new JuniorDistrictDirectorCommission($director, 4, 2026))->calculate();
        $cancelled = $directorSummary->getTeam()->getCancelledPolicies()->first();

        $this->assertNotNull($cancelled, 'The director must carry the cancelled policy');
        $this->assertSame(10, $cancelled['months_paid'], 'months_paid must cascade so the PDF and the next level agree');
        // The per-component split must be scaled the same way as the total,
        // otherwise base + complementary no longer reconcile to the devolution.
        $this->assertEqualsWithDelta(12.00, $cancelled['base_commission'], 0.01);
        $this->assertEqualsWithDelta(0.00, $cancelled['complementary_commission'], 0.01);
    }

    public function test_an_immediate_cancellation_devolves_the_same_fraction_at_both_levels(): void
    {
        $consultant = $this->makeUser('Consultant');
        $director = $this->makeUser('JuniorDistrictDirector');
        $consultant->supervisor_id = $director->id;
        $consultant->save();

        $type = $this->makeInsuranceType();
        // Cancelled in its first month, nothing ever collected. The clawback
        // still credits the agent one month (the `max(1, …)` floor the July
        // 2026 numbers were signed off on), so 11/12 comes back — the point of
        // this test is that BOTH levels use that same 11/12.
        $this->makeCancelledPolicy($consultant, $type, '2026-04-02', '2026-04-20', 4, 2026, 1200.0, 0);

        $consultantSummary = (new ConsultantCommission($consultant, 4, 2026))->calculate();
        $directorSummary = (new JuniorDistrictDirectorCommission($director, 4, 2026))->calculate();

        // 12% of 1200 = 144€/year → 11/12 = 132€.
        $this->assertEqualsWithDelta(132.00, $consultantSummary->getPersonal()->commission_refund, 0.01);
        // 6% of 1200 = 72€/year → 11/12 = 66€, exactly half of the producer's.
        $this->assertEqualsWithDelta(66.00, $directorSummary->getTeam()->commission_refund, 0.01);
        $this->assertEqualsWithDelta(
            $consultantSummary->getPersonal()->commission_refund / 2,
            $directorSummary->getTeam()->commission_refund,
            0.01,
            'The two levels must devolve the same fraction, differing only by their rate'
        );
    }

    // -------------------------------------------------------
    // LF-179 — carteira cancellations are not clawed back
    // -------------------------------------------------------

    public function test_carteira_cancellation_is_not_clawed_back(): void
    {
        $consultant = $this->makeUser('Consultant');
        $consultant->wallet_unlocked = true;
        $consultant->save();

        $type = $this->makeInsuranceType();

        // 13 months old at the cancel date → carteira, not first year.
        $policy = $this->makeCancelledPolicy($consultant, $type, '2025-02-07', '2026-03-10', 4, 2026, 1200.0, 12);

        $summary = (new ConsultantCommission($consultant, 4, 2026))->calculate();

        $this->assertEqualsWithDelta(
            0.00,
            $summary->getPersonal()->commission_refund,
            0.01,
            'A 12+ month policy is not a first-year cancellation'
        );
        $this->assertEqualsWithDelta(
            0.00,
            $summary->getPersonalWallet()->commission_refund,
            0.01,
            'LF-179: a carteira cancellation must not be devolved — the agent only stops receiving'
        );
        $this->assertEqualsWithDelta(0.00, $summary->commission_refund_total, 0.01);
        $this->assertGreaterThanOrEqual(0.0, $summary->gross_commission, 'It must not push the month negative');

        // And the agent genuinely stops receiving: a cancelled policy is out of
        // the wallet's renewal set.
        $this->assertSame(
            0,
            $summary->getPersonalWallet()->getActivePolicies()
                ->filter(fn ($row) => $row['policy']->id === $policy->id)
                ->count(),
            'A cancelled carteira policy must not keep paying renewals'
        );
    }

    public function test_carteira_cancellation_creates_no_debt_and_no_devolution_row(): void
    {
        $consultant = $this->makeUser('Consultant');
        $consultant->wallet_unlocked = true;
        $consultant->save();

        $type = $this->makeInsuranceType();
        $this->makeCancelledPolicy($consultant, $type, '2025-02-07', '2026-03-10', 4, 2026, 1200.0, 12);

        $summary = (new ConsultantCommission($consultant, 4, 2026))->calculate();
        CommissionToDBConverter::saveToDatabase($summary, $consultant->id);

        $commission = Commission::where('user_id', $consultant->id)->where('month', 4)->where('year', 2026)->first();

        // Assert the outcome explicitly instead of guarding on it — a bare
        // `if ($commission)` would pass silently either way. A month whose only
        // event is a carteira cancellation has nothing to pay and nothing to
        // claw back, so the converter correctly writes no commission at all.
        $this->assertNull(
            $commission,
            'A carteira-only cancellation month has no commission to record'
        );
        $this->assertSame(
            0,
            CommissionPolicy::where('user_id', $consultant->id)->where('status', 'C')->count(),
            'No devolution row may be written for a carteira cancellation'
        );

        $this->assertSame(
            0.0,
            CancellationDebtBalance::latestBalanceFor($consultant->id),
            'LF-179: the carteira cancellation must not leave the agent in saldo negativo'
        );
    }

    // -------------------------------------------------------
    // Debt amortization on regeneration
    // -------------------------------------------------------

    public function test_regeneration_reevaluates_a_deduction_that_consumed_the_whole_month(): void
    {
        $consultant = $this->makeUser('Consultant');
        $type = $this->makeInsuranceType();

        $activeStatus = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        // A plain month with commission to receive and no cancellations.
        Policy::create([
            'number' => '07/500001',
            'start_date' => '2026-04-10',
            'cancel_date' => null,
            'is_reactivated' => false,
            'base_api' => 1000,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id,
            'policy_status_id' => $activeStatus->id,
            'user_id' => $consultant->id,
        ]);

        $summary = (new ConsultantCommission($consultant, 4, 2026))->calculate();
        $preDebtNet = $summary->net_amount;
        $this->assertGreaterThan(0, $preDebtNet);

        // Simulate the generator having read a stale balance big enough to eat
        // the whole month, while the ledger itself is clean (debt already paid).
        $summary->cancellation_debt_deducted = $preDebtNet;
        $summary->net_amount = 0.0;

        CommissionToDBConverter::saveToDatabase($summary, $consultant->id);

        $commission = Commission::where('user_id', $consultant->id)->where('month', 4)->where('year', 2026)->first();
        $this->assertNotNull($commission);
        $this->assertEqualsWithDelta(
            0.00,
            (float) $commission->cancellation_debt_deducted,
            0.01,
            'With no debt on the ledger nothing may be withheld'
        );
        $this->assertEqualsWithDelta(
            $preDebtNet,
            (float) $commission->net_amount,
            0.01,
            'The agent must be paid the full month back'
        );
    }

    public function test_excluded_row_regeneration_deducts_the_debt_exactly_once(): void
    {
        $consultant = $this->makeUser('Consultant');
        $type = $this->makeInsuranceType();

        $activeStatus = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        // Two policies so excluding one still leaves a commission behind. 800€
        // of combined API stays under the 1.000€ first rappel tier, so the
        // month is pure first-year commission and the arithmetic is exact.
        foreach (['07/500011', '07/500012'] as $number) {
            Policy::create([
                'number' => $number,
                'start_date' => '2026-04-10',
                'cancel_date' => null,
                'is_reactivated' => false,
                'base_api' => 400,
                'complementary_api' => 0,
                'taxpayer_number' => '123456789',
                'insurance_type_id' => $type->id,
                'policy_status_id' => $activeStatus->id,
                'user_id' => $consultant->id,
            ]);
        }

        // First generation: gross 96 (2 × 400 × 12%), retention 4.80, net 91.20.
        $first = (new ConsultantCommission($consultant, 4, 2026))->calculate();
        CommissionToDBConverter::saveToDatabase($first, $consultant->id);

        $commission = Commission::where('user_id', $consultant->id)->where('month', 4)->where('year', 2026)->first();
        $this->assertNotNull($commission);
        $this->assertEqualsWithDelta(96.00, (float) $commission->gross_commission, 0.01);

        // Finance excludes one of the two policies from the month.
        $excluded = CommissionPolicy::where('commission_id', $commission->id)
            ->where('policy_number', '07/500011')
            ->where('status', 'A')
            ->first();
        $this->assertNotNull($excluded);
        $excluded->excluded_at = now();
        $excluded->exclusion_reason = 'Excluída para o teste';
        $excluded->save();

        // ...and the agent carries a real 20€ debt.
        CancellationDebtBalance::create([
            'user_id' => $consultant->id,
            'entry_type' => 'imported',
            'amount' => 20.0,
            'balance_after' => 20.0,
            'description' => 'Dívida histórica',
        ]);

        // Regenerate. The calculator still sees both policies, so the converter
        // has to strip the excluded one AND amortize the debt — the exclusion
        // block rebuilds net_amount from gross, which no longer contains the
        // deduction the generator had applied.
        $second = (new ConsultantCommission($consultant, 4, 2026))->calculate();
        $second->cancellation_debt_deducted = 20.0;                       // what CommissionGenerator does
        $second->net_amount = round($second->net_amount - 20.0, 2);

        CommissionToDBConverter::saveToDatabase($second, $consultant->id);

        $regenerated = Commission::where('user_id', $consultant->id)->where('month', 4)->where('year', 2026)->first();
        $this->assertNotNull($regenerated);

        // Gross 48 after the exclusion, retention 2.40, net 45.60, minus the 20€ debt.
        $this->assertEqualsWithDelta(48.00, (float) $regenerated->gross_commission, 0.01);
        $this->assertEqualsWithDelta(2.40, (float) $regenerated->retention_fund, 0.01);
        $this->assertEqualsWithDelta(20.00, (float) $regenerated->cancellation_debt_deducted, 0.01);
        $this->assertEqualsWithDelta(
            25.60,
            (float) $regenerated->net_amount,
            0.01,
            'The debt must come off the post-exclusion net once — carrying the stale deduction into preDebtNet paid the agent the full 45,60€'
        );
    }

    public function test_deduction_still_applies_when_the_ledger_really_carries_debt(): void
    {
        $consultant = $this->makeUser('Consultant');
        $type = $this->makeInsuranceType();

        $activeStatus = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        Policy::create([
            'number' => '07/500002',
            'start_date' => '2026-04-10',
            'cancel_date' => null,
            'is_reactivated' => false,
            'base_api' => 1000,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id,
            'policy_status_id' => $activeStatus->id,
            'user_id' => $consultant->id,
        ]);

        CancellationDebtBalance::create([
            'user_id' => $consultant->id,
            'entry_type' => 'imported',
            'amount' => 40.0,
            'balance_after' => 40.0,
            'description' => 'Dívida histórica',
        ]);

        $summary = (new ConsultantCommission($consultant, 4, 2026))->calculate();
        $preDebtNet = $summary->net_amount;

        CommissionToDBConverter::saveToDatabase($summary, $consultant->id);

        $commission = Commission::where('user_id', $consultant->id)->where('month', 4)->where('year', 2026)->first();
        $this->assertEqualsWithDelta(40.00, (float) $commission->cancellation_debt_deducted, 0.01);
        $this->assertEqualsWithDelta($preDebtNet - 40.00, (float) $commission->net_amount, 0.01);
    }

    // -------------------------------------------------------
    // LF-100928 (audit round 5) — months paid read from receipts, and the
    // refund rate of the hierarchy. Each test failed with its mutant applied.
    // -------------------------------------------------------

    private function paidReceipt(Policy $policy, ?string $from, ?string $to, float $premium = 100.0): void
    {
        PolicyPayment::create([
            'policy_id' => $policy->id,
            'receipt_number' => 'R' . $policy->id . '-' . fake()->unique()->numberBetween(1000, 99999),
            'payment_status' => 'paid',
            'premium_total' => $premium,
            'premium_commercial' => $premium,
            'period_from' => $from,
            'period_to' => $to,
            'payment_date' => $from ?? '2025-05-01',
        ]);
    }

    private function receiptPolicy(): Policy
    {
        $owner = $this->makeUser('Consultant');
        $type = InsuranceType::firstWhere('slug', 'home-life') ?? $this->makeInsuranceType();

        return $this->makeCancelledPolicy($owner, $type, '2025-05-01', '2026-03-30', 4, 2026, 1200.0, 0);
    }

    /** R1: more than a year of receipts still counts 12 months (nothing negative to claw back). */
    public function test_receipts_beyond_a_year_count_twelve_months(): void
    {
        $policy = $this->receiptPolicy();
        for ($i = 0; $i < 13; $i++) {
            $from = \Carbon\Carbon::parse('2025-05-01')->addMonthsNoOverflow($i);
            $this->paidReceipt($policy, $from->toDateString(), $from->copy()->addMonthNoOverflow()->subDay()->toDateString());
        }

        $this->assertSame(12, BaseCommissionCalculator::monthsPaidFromReceipts($policy->fresh()));
    }

    /** R2/R3: a receipt counts the months its period covers: an annual one is 12, a quarterly one (89 days) is 3. */
    public function test_a_receipt_counts_the_months_its_period_covers(): void
    {
        $annual = $this->receiptPolicy();
        $this->paidReceipt($annual, '2025-05-01', '2026-04-30', 1200.0);
        $this->assertSame(12, BaseCommissionCalculator::monthsPaidFromReceipts($annual->fresh()));

        $quarterly = $this->receiptPolicy();
        $this->paidReceipt($quarterly, '2025-05-01', '2025-07-29', 300.0);
        $this->assertSame(3, BaseCommissionCalculator::monthsPaidFromReceipts($quarterly->fresh()));
    }

    /** R4: a paid receipt without a period still counts as one month. */
    public function test_a_paid_receipt_without_period_counts_one_month(): void
    {
        $policy = $this->receiptPolicy();
        $this->paidReceipt($policy, '2025-05-01', '2025-05-31');
        $this->paidReceipt($policy, null, null);

        $this->assertSame(2, BaseCommissionCalculator::monthsPaidFromReceipts($policy->fresh()));
    }

    /** R7: a zero-premium "paid" receipt is not a month the client paid. */
    public function test_a_zero_premium_receipt_is_not_a_paid_month(): void
    {
        $policy = $this->receiptPolicy();
        $this->paidReceipt($policy, '2025-05-01', '2025-05-31');
        $this->paidReceipt($policy, '2025-06-01', '2025-06-30');
        $this->paidReceipt($policy, '2025-07-01', '2025-07-31', 0.0);

        $this->assertSame(2, BaseCommissionCalculator::monthsPaidFromReceipts($policy->fresh()));
    }

    /**
     * H3: the hierarchy refunds at the rate in force when the policy was SOLD.
     * The director's global rate went 6 % → 8 % on 01/12/2025, after the sale
     * (01/05/2025): the April 2026 clawback is 2/12 of 6 % of 1200 = 12 €, not 16 €.
     */
    public function test_hierarchy_refunds_at_the_rate_in_force_at_sale(): void
    {
        $consultant = $this->makeUser('Consultant');
        $director = $this->makeUser('JuniorDistrictDirector');
        $consultant->supervisor_id = $director->id;
        $consultant->save();

        $type = $this->makeInsuranceType();
        $this->makeCancelledPolicy($consultant, $type, '2025-05-01', '2026-03-30', 4, 2026, 1200.0, 10);

        $rate = fn (string $key, string $value) => CommissionSetting::updateOrCreate(
            ['category' => 'global', 'role' => 'JuniorDistrictDirector', 'user_id' => null,
                'insurance_type_slug' => 'home-life', 'setting_key' => $key],
            ['setting_value' => $value],
        );
        $base = $rate('base_commission', '0.08');
        $rate('complementary_commission', '0');
        CommissionSettingAudit::create([
            'commission_setting_id' => $base->id, 'old_value' => '0.06', 'new_value' => '0.08',
            'changed_by' => $director->id, 'change_reason' => 'test', 'created_at' => '2025-12-01 10:00:00',
        ]);
        $this->assertSame(1, CommissionSetting::where('category', 'global')->where('role', 'JuniorDistrictDirector')
            ->whereNull('user_id')->where('insurance_type_slug', 'home-life')->where('setting_key', 'base_commission')->count());

        $directorSummary = (new JuniorDistrictDirectorCommission($director, 4, 2026))->calculate();

        $this->assertEqualsWithDelta(
            12.00,
            $directorSummary->getTeam()->commission_refund,
            0.01,
            'The clawback must use the rate paid at sale, not the rate of the cancellation month'
        );
    }
}
