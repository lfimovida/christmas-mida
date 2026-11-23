<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\TeamDirectorCommission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100903 (audit round 4, commission inputs): the Team Director's team
 * carteira (policies of the team 12+ months old, paid in the month their
 * splitting falls due, +extra rate when the consultant's own carteira is
 * still locked) and the team rappel tier. Mutants T1-T6 survived.
 * Month computed: October 2026.
 */
class TeamDirectorWalletInputsTest extends TestCase
{
    use RefreshDatabase;

    private InsuranceType $type;

    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['TeamDirector', 'Consultant'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        $this->type = InsuranceType::firstWhere('slug', 'home-life') ?? InsuranceType::forceCreate([
            'business_sector_id' => $sector->id, 'name' => 'Vida Habitação', 'slug' => 'home-life', 'rv_code' => 'VH', 'acronym' => 'VH',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active') ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
    }

    private function director(string $teamUnlock = '2024-01-01'): User
    {
        $d = User::factory()->create();
        $d->assignRole('TeamDirector');
        $d->forceFill(['team_wallet_unlocked' => true, 'team_unlock_start_date' => $teamUnlock])->save();

        return $d->fresh();
    }

    private function consultant(User $director, bool $walletUnlocked = true, string $unlockStart = '2023-01-01'): User
    {
        $c = User::factory()->create();
        $c->assignRole('Consultant');
        $c->forceFill(['supervisor_id' => $director->id, 'wallet_unlocked' => $walletUnlocked, 'unlock_start_date' => $unlockStart])->save();

        return $c->fresh();
    }

    private function policy(User $owner, string $start, float $api = 1000, ?string $splitting = null): Policy
    {
        $splittingId = $splitting ? (PaymentSplitting::firstWhere('name', $splitting)
            ?? tap(new PaymentSplitting, fn ($p) => $p->forceFill(['name' => $splitting, 'order' => PaymentSplitting::count() + 1])->save()))->id : null;

        return Policy::create([
            'number' => '07/'.fake()->unique()->numberBetween(100000, 999999), 'start_date' => $start, 'cancel_date' => null,
            'is_reactivated' => false, 'base_api' => $api, 'complementary_api' => 0, 'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id, 'policy_status_id' => $this->active->id, 'user_id' => $owner->id,
            'payment_splitting_id' => $splittingId,
        ]);
    }

    /** policy id => team carteira commission for October 2026. */
    private function wallet(User $director): array
    {
        $calc = new TeamDirectorCommission($director, 10, 2026);
        $calc->calculateTotalToReceiveFromWallet();
        $wallet = (fn () => $this->commissionsSummary)->call($calc)->getTeamWallet();

        return $wallet->getActivePolicies()->mapWithKeys(fn ($r) => [$r['policy']->id => (float) $r['total_commission']])->all();
    }

    /** T1: a team total exactly on a tier pays that tier. */
    public function test_the_team_rappel_tier_includes_its_boundary(): void
    {
        $calc = new TeamDirectorCommission($this->director(), 10, 2026);

        $this->assertSame(0.0, (float) $calc->calculateRappel(5999.99));
        $this->assertSame(150.0, (float) $calc->calculateRappel(6000));
        $this->assertSame(300.0, (float) $calc->calculateRappel(12000));
    }

    /** T3: a policy turns carteira in its 12th month (exactly 12 months old counts). */
    public function test_a_policy_exactly_12_months_old_is_team_carteira(): void
    {
        $d = $this->director();
        $c = $this->consultant($d);
        $twelve = $this->policy($c, '2025-10-31');
        $eleven = $this->policy($c, '2025-11-30');

        $ids = array_keys($this->wallet($d));
        $this->assertContains($twelve->id, $ids);
        $this->assertNotContains($eleven->id, $ids);
    }

    /** T6: a quarterly policy pays in the months its quarter falls due, not every month. */
    public function test_a_split_policy_pays_only_when_its_installment_falls_due(): void
    {
        $d = $this->director();
        $c = $this->consultant($d);
        $due = $this->policy($c, '2025-07-31', 1000, 'Trimestral');     // 15 months → 15 % 3 = 0
        $notDue = $this->policy($c, '2025-08-31', 1000, 'Trimestral');  // 14 months

        $ids = array_keys($this->wallet($d));
        $this->assertContains($due->id, $ids);
        $this->assertNotContains($notDue->id, $ids);
    }

    /**
     * T4 + T5: the extra rate applies when the CONSULTANT's own carteira is still
     * locked for that policy; an unlocked consultant pays the plain rate even for
     * a policy that started before her unlock date.
     */
    public function test_the_extra_rate_only_for_a_consultant_whose_carteira_is_locked(): void
    {
        $d = $this->director();
        $locked = $this->consultant($d, false, '2026-01-01');
        $unlocked = $this->consultant($d, true, '2026-01-01');
        $pLocked = $this->policy($locked, '2024-10-15');
        $pUnlocked = $this->policy($unlocked, '2024-10-15');

        $w = $this->wallet($d);
        $this->assertGreaterThan(0, $w[$pUnlocked->id]);
        // config: carteira 1.5 % + extra 6 % = 7.5 % → 5 × the plain rate.
        $this->assertEqualsWithDelta(5 * $w[$pUnlocked->id], $w[$pLocked->id], 0.01);
    }

    /** T2: the team carteira starts at the director's team unlock date. */
    public function test_policies_before_the_team_unlock_date_are_out(): void
    {
        $d = $this->director('2024-01-01');
        $c = $this->consultant($d);
        $before = $this->policy($c, '2023-06-15');
        $after = $this->policy($c, '2024-03-15');

        [$count] = (new TeamDirectorCommission($d, 10, 2026))->calculateGlobalWalletAPI();
        $this->assertSame(1, $count);
        $this->assertNotContains($before->id, array_keys($this->wallet($d)));
        $this->assertContains($after->id, array_keys($this->wallet($d)));
    }
}
