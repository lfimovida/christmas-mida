<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100903 (audit round 4, commission inputs): the rappel clawback of a
 * first-year cancellation = the tier as awarded in the emission month minus
 * the tier without the policies being cancelled now (tiers 1000 → 100,
 * 2000 → 250; only home-life/full-life). Mutants A2, A3, A4, A7 survived.
 */
class RappelRefundForCancelledPoliciesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
    }

    private function type(string $slug): InsuranceType
    {
        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);

        return InsuranceType::firstWhere('slug', $slug) ?? InsuranceType::forceCreate([
            'business_sector_id' => $sector->id, 'name' => $slug, 'slug' => $slug,
            'rv_code' => strtoupper(substr($slug, 0, 2)), 'acronym' => strtoupper(substr($slug, 0, 2)),
        ]);
    }

    /** A February policy; $cancel: null (active), 'now' (cancelled in this cycle) or 'earlier'. */
    private function policy(float $api, ?string $cancel = null, string $slug = 'home-life'): Policy
    {
        static $n = 0;
        $status = PolicyStatus::firstWhere('slug', 'active') ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        $cycle = ['now' => [10, '2026-10-12'], 'earlier' => [5, '2026-05-12']][$cancel] ?? null;

        return Policy::create([
            'number' => '07/'.str_pad((string) ++$n, 6, '0', STR_PAD_LEFT), 'start_date' => '2026-02-10',
            'cancel_date' => $cycle[1] ?? null, 'cancellation_cycle_year' => $cycle ? 2026 : null, 'cancellation_cycle_month' => $cycle[0] ?? null,
            'is_reactivated' => false, 'base_api' => $api, 'complementary_api' => 0, 'taxpayer_number' => '249876543',
            'insurance_type_id' => $this->type($slug)->id, 'policy_status_id' => $status->id, 'user_id' => $this->owner->id,
        ])->load('insuranceType');
    }

    private function refund(Policy ...$cancelledNow): float
    {
        return BaseCommissionCalculator::rappelRefundForCancelledPolicies($this->owner, collect($cancelledNow), 'Consultant');
    }

    /** A2: the policies cancelled now count in the month as it was awarded. */
    public function test_the_policies_cancelled_now_count_in_the_awarded_month(): void
    {
        $this->policy(600);
        $gone = $this->policy(600, 'now');

        $this->assertSame(100.0, $this->refund($gone), '1 200 € → tier 100; 600 € → 0');
    }

    /** A3: a policy cancelled in an earlier cycle was clawed back then, it is out of the award. */
    public function test_a_policy_cancelled_in_an_earlier_cycle_is_out(): void
    {
        $this->policy(1000, 'earlier');
        $this->policy(600);
        $gone = $this->policy(600, 'now');

        $this->assertSame(100.0, $this->refund($gone));
    }

    /** A4: the refund is the tier DROP, not the whole tier. */
    public function test_the_refund_is_the_tier_drop(): void
    {
        $this->policy(1500);
        $gone = $this->policy(600, 'now');

        $this->assertSame(150.0, $this->refund($gone), '2 100 € → 250; 1 500 € → 100');
    }

    /** A7: other insurance types never counted toward the rappel. */
    public function test_non_rappel_types_are_out_of_the_award(): void
    {
        $this->policy(1000, null, 'health-hospitalization');
        $this->policy(600);
        $gone = $this->policy(600, 'now');

        $this->assertSame(100.0, $this->refund($gone));
    }
}
