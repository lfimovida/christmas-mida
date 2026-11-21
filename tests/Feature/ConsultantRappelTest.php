<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\ConsultantCommission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100903 (audit round 4, commission inputs): the consultant's rappel
 * (bonus by monthly API tier, config commissions.insurances.rappel.Consultant:
 * 1000 → 100, 2000 → 250, ...; only home-life and full-life count). Mutants
 * B1-B4 survived every test.
 */
class ConsultantRappelTest extends TestCase
{
    use RefreshDatabase;

    private function consultant(): User
    {
        Role::findOrCreate('Consultant', 'web');
        $u = User::factory()->create();
        $u->assignRole('Consultant');

        return $u;
    }

    private function type(string $slug): InsuranceType
    {
        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);

        return InsuranceType::firstWhere('slug', $slug) ?? InsuranceType::forceCreate([
            'business_sector_id' => $sector->id, 'name' => $slug, 'slug' => $slug,
            'rv_code' => strtoupper(substr($slug, 0, 2)), 'acronym' => strtoupper(substr($slug, 0, 2)),
        ]);
    }

    private function policy(User $owner, string $slug, float $api): Policy
    {
        static $n = 0;
        $status = PolicyStatus::firstWhere('slug', 'active') ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        return Policy::create([
            'number' => '07/'.str_pad((string) ++$n, 6, '0', STR_PAD_LEFT), 'start_date' => '2026-10-06', 'cancel_date' => null,
            'is_reactivated' => false, 'base_api' => $api, 'complementary_api' => 0, 'taxpayer_number' => '249876543',
            'insurance_type_id' => $this->type($slug)->id, 'policy_status_id' => $status->id, 'user_id' => $owner->id,
        ]);
    }

    /** B1 + B2: a total exactly on a tier pays that tier; between tiers, the highest tier reached. */
    public function test_the_rappel_tier_is_the_highest_one_reached_including_its_boundary(): void
    {
        $calc = new ConsultantCommission($this->consultant(), 10, 2026);

        $this->assertSame(0.0, (float) $calc->calculateRappel(999.99));
        $this->assertSame(100.0, (float) $calc->calculateRappel(1000));
        $this->assertSame(250.0, (float) $calc->calculateRappel(2000));
        $this->assertSame(250.0, (float) $calc->calculateRappel(2999.99));
        $this->assertSame(1500.0, (float) $calc->calculateRappel(9000));
    }

    /**
     * B3 + B4 (month without paid receipts → policy-based path): only rappel
     * types count toward the tier, and the rappel is part of what she receives.
     */
    public function test_only_rappel_types_count_and_the_rappel_is_paid(): void
    {
        $u = $this->consultant();
        $this->policy($u, 'home-life', 1500);
        $this->policy($u, 'health-hospitalization', 3000);

        $calc = new ConsultantCommission($u, 10, 2026);
        [, $total] = $calc->calculateTotalToReceiveInMonth();
        $personal = (fn () => $this->commissionsSummary)->call($calc)->getPersonal();
        $policiesCommission = round($personal->getActivePolicies()->sum('total_commission'), 2);

        $this->assertSame(100.0, (float) $personal->bonus_receivable, 'tier of the 1 500 € home-life API only');
        $this->assertSame(round($policiesCommission + 100, 2), round((float) $personal->commission_receivable, 2));
        $this->assertSame(round($policiesCommission + 100, 2), round((float) $total, 2));
    }
}
