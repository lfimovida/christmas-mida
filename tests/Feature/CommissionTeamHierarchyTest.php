<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\Supervision;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\Commissions\CoordinatorCommission;
use App\Services\Commissions\JuniorDistrictDirectorCommission;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100118 / LF-100119 — who is in a team at the commission date.
 *
 *  1. LF-100118: the dated Supervision rows and users.supervisor_id are two
 *     sources for "who supervises whom". subordinatesAt() used the FK fallback
 *     for a supervisor with no Supervision rows WITHOUT checking whether those
 *     people already had an active row under someone else, so the same
 *     subordinate reached the team walk through both paths and their
 *     production was counted twice in the director above.
 *
 *  2. LF-100119: BaseCommissionCalculator::calculate() recursed into every
 *     subordinate with no visited-set, so a self-supervision or an A ↔ B cycle
 *     in the supervision data made the monthly close recurse forever.
 */
class CommissionTeamHierarchyTest extends TestCase
{
    use RefreshDatabase;

    private const MONTH = 4;
    private const YEAR = 2026;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);

        BaseCommissionCalculator::forgetReceiptCoverage();
    }

    private function makeUser(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    /** An open Supervision row (registo interno) from before the commission month. */
    private function supervise(User $supervisor, User $user): void
    {
        Supervision::create([
            'user_id' => $user->id,
            'supervisor_id' => $supervisor->id,
            'start_date' => '2026-01-05',
            'end_date' => null,
        ]);
    }

    private function makeInsuranceType(): InsuranceType
    {
        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);

        return InsuranceType::firstWhere('slug', 'home-life') ?? InsuranceType::forceCreate([
            'business_sector_id' => $sector->id,
            'name' => 'Vida Habitação',
            'slug' => 'home-life',
            'rv_code' => 'VH',
            'acronym' => 'VH',
        ]);
    }

    /**
     * A 1200€ policy of $owner (sold 06/2025, inside a team director's current
     * unlock year, so his team sees it) cancelled in the April 2026 cycle with 10 of 12
     * months paid: a district director devolves 6% × 1200 × 2/12 = 12€ for it
     * (the arithmetic CancellationClawbackTest pins). Counted twice it is 24€.
     */
    private function makeCancelledPolicy(User $owner): Policy
    {
        $activeStatus = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        $policy = Policy::create([
            'number' => '07/' . fake()->unique()->numberBetween(100000, 999999),
            'start_date' => '2025-06-01',
            'cancel_date' => '2026-03-30',
            'cancellation_cycle_month' => self::MONTH,
            'cancellation_cycle_year' => self::YEAR,
            'is_reactivated' => false,
            'base_api' => 1200.0,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->makeInsuranceType()->id,
            'policy_status_id' => $activeStatus->id,
            'user_id' => $owner->id,
        ]);

        for ($i = 0; $i < 10; $i++) {
            $from = Carbon::parse('2025-06-01')->addMonthsNoOverflow($i);
            PolicyPayment::create([
                'policy_id' => $policy->id,
                'receipt_number' => 'R' . $policy->id . '-' . $i,
                'payment_status' => 'paid',
                'premium_total' => 100.0,
                'premium_commercial' => 100.0,
                'period_from' => $from->toDateString(),
                'period_to' => $from->copy()->addMonthNoOverflow()->subDay()->toDateString(),
                'payment_date' => $from->toDateString(),
            ]);
        }

        PolicyPayment::create([
            'policy_id' => $policy->id,
            'receipt_number' => 'R' . $policy->id . '-C',
            'payment_status' => 'cancelled',
            'premium_total' => 100.0,
            'premium_commercial' => 100.0,
            'period_from' => '2026-03-30',
            'period_to' => '2026-03-30',
            'due_date' => '2026-03-30',
        ]);

        return $policy;
    }

    private function teamCancelledNumbers($summary): array
    {
        return $summary->getTeam()->getCancelledPolicies()
            ->map(fn ($row) => $row['policy']->number)
            ->sort()->values()->all();
    }

    private function aprilEnd(): Carbon
    {
        return Carbon::create(self::YEAR, self::MONTH, 1)->endOfMonth();
    }

    // -------------------------------------------------------
    // LF-100118 — one subordinate, one path
    // -------------------------------------------------------

    public function test_subordinate_with_a_supervision_row_elsewhere_is_not_pulled_in_by_the_fk_fallback(): void
    {
        $director = $this->makeUser('JuniorDistrictDirector');
        $teamDirector = $this->makeUser('TeamDirector');
        $consultant = $this->makeUser('Consultant', ['supervisor_id' => $teamDirector->id]);

        // The registos internos put the consultant straight under the director…
        $this->supervise($director, $teamDirector);
        $this->supervise($director, $consultant);
        // …while the FK still names the team director, who has no rows of his own.

        $ids = $teamDirector->subordinatesAt($this->aprilEnd())->pluck('id')->all();

        $this->assertNotContains(
            $consultant->id,
            $ids,
            'An active Supervision row is the answer for that date; the FK fallback must not claim the same person'
        );
    }

    public function test_the_fk_fallback_still_builds_the_team_of_users_without_supervision_rows(): void
    {
        $teamDirector = $this->makeUser('TeamDirector');
        $legacy = $this->makeUser('Consultant', ['supervisor_id' => $teamDirector->id]);
        $alsoLegacy = $this->makeUser('Consultant', ['supervisor_id' => $teamDirector->id]);

        $ids = $teamDirector->subordinatesAt($this->aprilEnd())->pluck('id')->sort()->values()->all();

        $this->assertSame(
            collect([$legacy->id, $alsoLegacy->id])->sort()->values()->all(),
            $ids,
            'People who never had a Supervision row keep their team through users.supervisor_id'
        );
    }

    public function test_production_reachable_through_supervision_and_supervisor_id_is_counted_once(): void
    {
        $director = $this->makeUser('JuniorDistrictDirector');
        $middle = $this->makeUser('JuniorDistrictDirector');
        $consultant = $this->makeUser('Consultant', ['supervisor_id' => $middle->id]);

        // Director ← middle and director ← consultant through Supervision; the
        // middle director has no rows, so on main his team came from the FK and
        // named the consultant again.
        $this->supervise($director, $middle);
        $this->supervise($director, $consultant);

        $policy = $this->makeCancelledPolicy($consultant);

        $summary = (new JuniorDistrictDirectorCommission($director, self::MONTH, self::YEAR))->calculate();

        $this->assertSame([$policy->number], $this->teamCancelledNumbers($summary), 'One policy, one team row');
        $this->assertEqualsWithDelta(12.00, $summary->getTeam()->commission_refund, 0.01, 'Counted once: 6% × 1200 × 2/12');
    }

    public function test_production_under_a_team_director_reachable_twice_is_counted_once(): void
    {
        // The shape of the production case: a team director and his consultant
        // both sit under the district director in Supervision, while the
        // consultant's FK still points at the team director.
        $director = $this->makeUser('JuniorDistrictDirector');
        $teamDirector = $this->makeUser('TeamDirector', ['unlock_start_date' => '2026-01-01', 'team_unlock_start_date' => '2025-06-01']);
        $consultant = $this->makeUser('Consultant', ['supervisor_id' => $teamDirector->id, 'unlock_start_date' => '2026-01-01']);

        $this->supervise($director, $teamDirector);
        $this->supervise($director, $consultant);

        $policy = $this->makeCancelledPolicy($consultant);

        $summary = (new JuniorDistrictDirectorCommission($director, self::MONTH, self::YEAR))->calculate();

        $this->assertSame([$policy->number], $this->teamCancelledNumbers($summary));
        $this->assertEqualsWithDelta(12.00, $summary->getTeam()->commission_refund, 0.01);
    }

    // -------------------------------------------------------
    // LF-100119 — cycles terminate, are logged, and keep real production
    // -------------------------------------------------------

    public function test_a_two_node_supervision_cycle_terminates_logs_and_keeps_the_rest_of_the_team(): void
    {
        Log::spy();

        $a = $this->makeUser('JuniorDistrictDirector');
        $b = $this->makeUser('Coordinator');
        $consultant = $this->makeUser('Consultant');

        $this->supervise($a, $b);
        $this->supervise($b, $a);
        $this->supervise($b, $consultant);

        $policy = $this->makeCancelledPolicy($consultant);

        $summary = (new JuniorDistrictDirectorCommission($a, self::MONTH, self::YEAR))->calculate();

        $this->assertSame([$policy->number], $this->teamCancelledNumbers($summary), 'The consultant below the cycle still counts, once');
        $this->assertEqualsWithDelta(12.00, $summary->getTeam()->commission_refund, 0.01);

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($message) => str_contains($message, "#{$a->id}") && str_contains($message, "#{$b->id}")
        );

        // And from the other end of the cycle.
        $other = (new CoordinatorCommission($b, self::MONTH, self::YEAR))->calculate();
        $this->assertSame([$policy->number], $this->teamCancelledNumbers($other));
    }

    public function test_self_supervision_terminates_and_keeps_the_team(): void
    {
        Log::spy();

        $director = $this->makeUser('JuniorDistrictDirector', []);
        $director->update(['supervisor_id' => $director->id]);
        $consultant = $this->makeUser('Consultant');

        $this->supervise($director, $director);
        $this->supervise($director, $consultant);

        $policy = $this->makeCancelledPolicy($consultant);

        $summary = (new JuniorDistrictDirectorCommission($director, self::MONTH, self::YEAR))->calculate();

        $this->assertSame([$policy->number], $this->teamCancelledNumbers($summary));
        $this->assertEqualsWithDelta(12.00, $summary->getTeam()->commission_refund, 0.01);
        $this->assertNotContains($director->id, $director->subordinatesAt($this->aprilEnd())->pluck('id')->all());

        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, "#{$director->id}"));
    }

    public function test_a_cycle_closed_through_a_team_director_does_not_bring_the_director_into_his_own_team(): void
    {
        Log::spy();

        $director = $this->makeUser('JuniorDistrictDirector');
        $teamDirector = $this->makeUser('TeamDirector', ['unlock_start_date' => '2026-01-01', 'team_unlock_start_date' => '2025-06-01']);
        $consultant = $this->makeUser('Consultant', ['unlock_start_date' => '2026-01-01']);

        $this->supervise($director, $teamDirector);
        $this->supervise($teamDirector, $director);
        $this->supervise($teamDirector, $consultant);

        $own = $this->makeCancelledPolicy($director);
        $policy = $this->makeCancelledPolicy($consultant);

        $summary = (new JuniorDistrictDirectorCommission($director, self::MONTH, self::YEAR))->calculate();

        $this->assertSame([$policy->number], $this->teamCancelledNumbers($summary), "The director's own policy must not come back as team production");
        $this->assertNotContains($own->number, $this->teamCancelledNumbers($summary));

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($message) => str_contains($message, "#{$director->id}") && str_contains($message, "#{$teamDirector->id}")
        );
    }
}
