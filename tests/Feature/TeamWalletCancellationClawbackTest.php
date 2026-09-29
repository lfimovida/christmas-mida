<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionSetting;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\Commissions\CommissionToDBConverter;
use App\Services\Commissions\TeamDirectorCommission;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100419 — the Team Director's TEAM carteira (WT) follows the LF-179 rule.
 *
 * André, 29/09/2026: «team wallet should also never force payment back». When a
 * team policy that is already carteira (12+ months at the cancel date) cancels,
 * the director simply stops receiving team wallet commission on it; nothing
 * already paid is devolved. First-year team cancellations keep their
 * proportional clawback, untouched.
 */
class TeamWalletCancellationClawbackTest extends TestCase
{
    use RefreshDatabase;

    private InsuranceType $type;
    private PolicyStatus $activeStatus;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'TeamDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);

        BaseCommissionCalculator::forgetReceiptCoverage();

        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        // A rappel-ineligible life product, so the bonus clawback stays out of the arithmetic.
        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => $sector->id,
            'name' => 'Vida Habitação',
            'slug' => 'home-life',
            'rv_code' => 'VH',
            'acronym' => 'VH',
        ]);

        $this->activeStatus = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
    }

    /** A Team Director with the team carteira unlocked and one consultant in the team. */
    private function makeTeam(): array
    {
        $director = User::factory()->create();
        $director->assignRole('TeamDirector');
        $director->forceFill([
            'team_wallet_unlocked' => true,
            'team_unlock_start_date' => '2023-01-01',
        ])->save();

        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        $consultant->forceFill([
            'supervisor_id' => $director->id,
            'wallet_unlocked' => true,
            'unlock_start_date' => '2023-01-01',
        ])->save();

        return [$director, $consultant];
    }

    private function makePolicy(User $owner, string $startDate, ?string $cancelDate, float $baseApi): Policy
    {
        return Policy::create([
            'number' => '07/' . fake()->unique()->numberBetween(100000, 999999),
            'start_date' => $startDate,
            'cancel_date' => $cancelDate,
            'cancellation_cycle_month' => $cancelDate ? 4 : null,
            'cancellation_cycle_year' => $cancelDate ? 2026 : null,
            'is_reactivated' => false,
            'base_api' => $baseApi,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->activeStatus->id,
            'user_id' => $owner->id,
        ]);
    }

    /** A policy cancelled in the 4/2026 cycle with $monthsPaid paid receipts plus the cancelled one. */
    private function makeCancelledPolicy(User $owner, string $startDate, string $cancelDate, float $baseApi, int $monthsPaid): Policy
    {
        $policy = $this->makePolicy($owner, $startDate, $cancelDate, $baseApi);

        for ($i = 0; $i < $monthsPaid; $i++) {
            $from = Carbon::parse($startDate)->addMonthsNoOverflow($i);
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

    private function cancelledRow($detail, Policy $policy): ?array
    {
        return $detail->getCancelledPolicies()->first(fn ($row) => $row['policy']->id === $policy->id);
    }

    public function test_team_carteira_cancellation_is_not_clawed_back_from_the_director(): void
    {
        [$director, $consultant] = $this->makeTeam();

        // An active carteira policy renewing in April: proves the team wallet is
        // really unlocked and paying, so the zero below is the rule, not a lock.
        $active = $this->makePolicy($consultant, '2024-04-15', null, 600.0);
        // 25 months old at the cancel date → carteira, cancelled in the April cycle.
        $cancelled = $this->makeCancelledPolicy($consultant, '2024-03-01', '2026-04-10', 1200.0, 12);

        $summary = (new TeamDirectorCommission($director, 4, 2026))->calculate();
        $teamWallet = $summary->getTeamWallet();

        // Positive anchors: the team wallet pays on the active policy and the
        // cancelled one is recorded in the WT section with its API.
        $this->assertGreaterThan(0.0, $teamWallet->commission_receivable, 'The team carteira must be unlocked and paying');
        $this->assertTrue(
            $teamWallet->getActivePolicies()->contains(fn ($row) => $row['policy']->id === $active->id),
            'The active carteira policy must pay the director this month'
        );
        $row = $this->cancelledRow($teamWallet, $cancelled);
        $this->assertIsArray($row, 'The cancelled carteira policy stays visible in the team wallet');
        $this->assertEqualsWithDelta(1200.0, $row['total_api'], 0.01);
        $this->assertEqualsWithDelta(1200.0, $teamWallet->cancelled_api, 0.01);

        // The rule: nothing is devolved.
        $this->assertEqualsWithDelta(0.0, $row['total_commission'], 0.001, 'LF-100419: no clawback on a team carteira cancellation');
        $this->assertEqualsWithDelta(0.0, $row['base_commission'], 0.001);
        $this->assertEqualsWithDelta(0.0, $row['complementary_commission'], 0.001);
        $this->assertEqualsWithDelta(0.0, $teamWallet->commission_refund, 0.001, 'LF-100419: the director only stops receiving');
        $this->assertEqualsWithDelta(0.0, $summary->commission_refund_total, 0.001);

        // And the director really stops receiving on it.
        $this->assertFalse(
            $teamWallet->getActivePolicies()->contains(fn ($row) => $row['policy']->id === $cancelled->id),
            'A cancelled carteira policy must not keep paying the team wallet'
        );

        // Gross is exactly what the director receives: nothing subtracted.
        $this->assertEqualsWithDelta(
            round(
                $summary->getPersonal()->commission_receivable + $summary->getPersonalWallet()->commission_receivable
                + $summary->getTeam()->commission_receivable + $teamWallet->commission_receivable,
                2
            ),
            $summary->gross_commission,
            0.01
        );
    }

    public function test_first_year_team_cancellation_keeps_its_proportional_clawback(): void
    {
        [$director, $consultant] = $this->makeTeam();

        // 1200€ of API, cancelled at 10 months with 10 receipts paid → 2/12 devolved.
        $firstYear = $this->makeCancelledPolicy($consultant, '2025-05-01', '2026-03-30', 1200.0, 10);
        // And a carteira cancellation in the same cycle, which must add nothing.
        $carteira = $this->makeCancelledPolicy($consultant, '2024-03-01', '2026-04-10', 1200.0, 12);

        $summary = (new TeamDirectorCommission($director, 4, 2026))->calculate();

        $rate = CommissionSetting::getInsuranceRates('first_year', 'TeamDirector', 'home-life', Carbon::parse('2025-05-01'));
        $expected = round(1200.0 / 12 * 2 * $rate['base_commission'], 2);
        $this->assertGreaterThan(0.0, $expected, 'The fixture needs a non-zero team first-year rate');

        $row = $this->cancelledRow($summary->getTeam(), $firstYear);
        $this->assertIsArray($row, 'The first-year cancellation is devolved in the team (T) section');
        $this->assertSame(10, $row['months_paid']);
        $this->assertEqualsWithDelta($expected, $row['total_commission'], 0.01);
        $this->assertEqualsWithDelta($expected, $summary->getTeam()->commission_refund, 0.01, 'First-year clawback is unchanged');

        $this->assertNull($this->cancelledRow($summary->getTeam(), $carteira), 'A carteira policy is never a first-year cancellation');
        $this->assertEqualsWithDelta(0.0, $summary->getTeamWallet()->commission_refund, 0.001);
        $this->assertEqualsWithDelta($expected, $summary->commission_refund_total, 0.01, 'Only the first-year cancellation is devolved');
    }

    public function test_the_twelve_month_boundary_splits_first_year_from_carteira(): void
    {
        [$director, $consultant] = $this->makeTeam();

        // 11 whole months at the cancel date → still first year: 1/12 devolved.
        $elevenMonths = $this->makeCancelledPolicy($consultant, '2025-04-05', '2026-03-20', 1200.0, 11);
        // 12 whole months at the cancel date, but only 10 receipts paid → carteira
        // all the same (age decides, not receipts): nothing devolved anywhere.
        $twelveMonths = $this->makeCancelledPolicy($consultant, '2025-03-05', '2026-03-20', 1200.0, 10);

        $summary = (new TeamDirectorCommission($director, 4, 2026))->calculate();

        $rate = CommissionSetting::getInsuranceRates('first_year', 'TeamDirector', 'home-life', Carbon::parse('2025-04-05'));
        $expected = round(1200.0 / 12 * 1 * $rate['base_commission'], 2);
        $this->assertGreaterThan(0.0, $expected);

        $row = $this->cancelledRow($summary->getTeam(), $elevenMonths);
        $this->assertIsArray($row, 'An 11-month cancellation is a first-year devolution');
        $this->assertEqualsWithDelta($expected, $row['total_commission'], 0.01);

        $this->assertIsArray($this->cancelledRow($summary->getTeamWallet(), $twelveMonths), 'The 12-month policy is recorded in the team carteira');
        $this->assertNull($this->cancelledRow($summary->getTeam(), $twelveMonths), 'A 12-month policy is carteira, never a first-year devolution');
        $this->assertEqualsWithDelta(0.0, $summary->getTeamWallet()->commission_refund, 0.001);
        $this->assertEqualsWithDelta($expected, $summary->commission_refund_total, 0.01, 'Only the 11-month policy is devolved');
    }

    public function test_saved_commission_carries_no_team_wallet_devolution(): void
    {
        [$director, $consultant] = $this->makeTeam();

        $active = $this->makePolicy($consultant, '2024-04-15', null, 600.0);
        $firstYear = $this->makeCancelledPolicy($consultant, '2025-05-01', '2026-03-30', 1200.0, 10);
        $carteira = $this->makeCancelledPolicy($consultant, '2024-03-01', '2026-04-10', 1200.0, 12);

        $summary = (new TeamDirectorCommission($director, 4, 2026))->calculate();
        $expectedRefund = $summary->getTeam()->commission_refund;
        $this->assertGreaterThan(0.0, $expectedRefund);

        CommissionToDBConverter::saveToDatabase($summary, $director->id);

        $commission = Commission::where('user_id', $director->id)->where('month', 4)->where('year', 2026)->first();
        $this->assertNotNull($commission);
        $this->assertEqualsWithDelta($expectedRefund, (float) $commission->commission_refund_total, 0.01, 'Only the first-year devolution is stored');

        // Positive anchors: the WT section is saved (the active carteira row is
        // there) and the first-year devolution row keeps its value.
        $this->assertSame(1, CommissionPolicy::where('commission_id', $commission->id)
            ->where('type', 'WT')->where('status', 'A')
            ->where('policy_number', $active->number)->count(), 'The team carteira section is saved');
        $tRow = CommissionPolicy::where('commission_id', $commission->id)
            ->where('type', 'T')->where('status', 'C')
            ->where('policy_number', $firstYear->number)->first();
        $this->assertNotNull($tRow);
        $this->assertEqualsWithDelta($expectedRefund, (float) $tRow->total_commission, 0.01, 'The first-year devolution row is unchanged');

        // The converter drops zero-value C rows (as for the personal carteira), so
        // a team carteira cancellation leaves no devolution row at all.
        $this->assertSame(0, CommissionPolicy::where('commission_id', $commission->id)
            ->where('type', 'WT')->where('status', 'C')->count(), 'LF-100419: no devolution row on WT');
        $this->assertSame(0, CommissionPolicy::where('commission_id', $commission->id)
            ->where('policy_number', $carteira->number)->where('status', 'C')->count());
    }
}
