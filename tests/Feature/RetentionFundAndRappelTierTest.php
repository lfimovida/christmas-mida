<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionSetting;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100845 — the money audit found no test that pins the retention fund cap
 * or the rappel tier boundary: mutants that withhold past the cap, ignore what
 * was already withheld, or drop a tier for an API exactly on its threshold all
 * left the whole money suite green. Expected values are read from the live
 * settings (cap, percentage, tiers), never from literals chosen here.
 */
class RetentionFundAndRappelTierTest extends TestCase
{
    use RefreshDatabase;

    private const MONTH = 6;

    private const YEAR = 2026;

    private float $cap;

    private float $pct;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Consultant', 'web');
        $this->cap = CommissionSetting::getRetentionFundCap();
        $this->pct = CommissionSetting::getRetentionPercentage();
        $this->assertGreaterThan(0, $this->cap, 'the capped branch is the production path');
        $this->assertGreaterThan(0, $this->pct);
    }

    /** A gross whose full withholding is clearly more than $margin. */
    private function grossWithholding(float $atLeast): float
    {
        return round(($atLeast * 4) / $this->pct, 2);
    }

    private function retention(float $gross, User $user): float
    {
        return BaseCommissionCalculator::computeRetentionFund($gross, $user->id, self::MONTH, self::YEAR);
    }

    private function priorCommission(User $user, int $year, int $month, float $retention): void
    {
        $status = CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);
        Commission::create([
            'commission_status_id' => $status->id,
            'user_id' => $user->id, 'year' => $year, 'month' => $month, 'total_api' => 0,
            'gross_commission' => 0, 'retention_fund' => $retention, 'net_amount' => 0,
        ]);
    }

    public function test_under_the_cap_the_full_percentage_is_withheld(): void
    {
        $user = User::factory()->create();
        $gross = $this->grossWithholding(10);

        $this->assertSame(round($gross * $this->pct, 2), $this->retention($gross, $user));
    }

    public function test_crossing_the_cap_withholds_only_what_is_left(): void
    {
        $user = User::factory()->create(['opening_retention_fund' => $this->cap - 10]);
        $gross = $this->grossWithholding(10);
        $this->assertGreaterThan(10, round($gross * $this->pct, 2), 'live control: the full 5% would pass the cap');

        $this->assertSame(10.0, $this->retention($gross, $user));
    }

    public function test_at_the_cap_nothing_more_is_withheld(): void
    {
        $user = User::factory()->create(['opening_retention_fund' => $this->cap]);

        $this->assertSame(0.0, $this->retention($this->grossWithholding(10), $user));
    }

    public function test_prior_months_count_towards_the_cap_but_this_month_and_later_do_not(): void
    {
        $user = User::factory()->create();
        $this->priorCommission($user, self::YEAR - 1, 12, $this->cap - 30);
        $this->priorCommission($user, self::YEAR, self::MONTH - 1, 20);
        // A regeneration of this month, and a later month, must not count.
        $this->priorCommission($user, self::YEAR, self::MONTH, 999);
        $this->priorCommission($user, self::YEAR, self::MONTH + 1, 999);
        // Another person's prior retention never counts towards this user's cap (t3z review: dropping the
        // user_id filter survived the file).
        $this->priorCommission(User::factory()->create(), self::YEAR, self::MONTH - 1, 999);

        $this->assertSame(10.0, $this->retention($this->grossWithholding(10), $user));
    }

    public function test_a_cancellation_from_exactly_the_lowest_rappel_tier_claws_back_that_tier(): void
    {
        $slugs = CommissionSetting::getRappelInsuranceSlugs('Consultant');
        $tiers = CommissionSetting::getRappelTiers('Consultant');
        $this->assertNotEmpty($slugs);
        $this->assertNotEmpty($tiers);
        $threshold = (float) min(array_keys($tiers));
        $bonus = (float) $tiers[(int) $threshold];

        $user = User::factory()->create();
        $user->assignRole('Consultant');
        $type = InsuranceType::forceCreate([
            'business_sector_id' => BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros'])->id,
            'name' => 'Rappel '.$slugs[0], 'slug' => $slugs[0], 'rv_code' => 'RP', 'acronym' => 'RP',
        ]);
        $status = PolicyStatus::firstWhere('slug', 'active') ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        $policy = fn (array $extra) => Policy::create($extra + [
            'number' => '07/'.fake()->unique()->numberBetween(100000, 999999),
            'start_date' => sprintf('%d-%02d-10', self::YEAR, self::MONTH),
            'is_reactivated' => false, 'base_api' => $threshold / 2, 'complementary_api' => 0,
            'taxpayer_number' => '123456789', 'insurance_type_id' => $type->id,
            'policy_status_id' => $status->id, 'user_id' => $user->id,
        ]);
        // Two policies of the month add up to exactly the threshold; one is cancelled.
        $policy([]);
        $cancelled = $policy(['cancel_date' => sprintf('%d-%02d-01', self::YEAR, self::MONTH + 2),
            'cancellation_cycle_month' => self::MONTH + 2, 'cancellation_cycle_year' => self::YEAR]);

        $refund = BaseCommissionCalculator::rappelRefundForCancelledPolicies($user, collect([$cancelled->load('insuranceType')]), 'Consultant');

        $this->assertSame($bonus, $refund, 'the month was awarded the lowest tier (API exactly on it) and now falls below it');
    }
}
