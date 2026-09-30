<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Models\Funding;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1390 — André's decision of 21/09/2026: the «Meta de financiamentos» bar
 * of the Pessoal tab is measured over the last 12 ROLLING months, not the
 * calendar year. A deed counts for exactly one year after its date.
 *
 * The clock is frozen on 15/09/2026, so the window is 16/09/2025 → today.
 * Every amount is a different power of ten, so each possible defect yields a
 * sum no other defect yields:
 *   calendar year (whereYear)        → 1 000
 *   window one day too wide (>= -1y)  → 11 100 + 20 000
 *   no window at all                  → 11 100 + 20 000 + 40 000
 *   window one day too narrow (> +1d) → 11 000
 */
class FundingTargetRollingWindowTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function userWithRole(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function deed(User $owner, string $date, float $amount): void
    {
        Funding::create([
            'number' => 'LFS.09.' . str_pad((string) ++$this->n, 3, '0', STR_PAD_LEFT),
            'deed_date' => $date,
            'deed_amount' => $amount,
            'user_id' => $owner->id,
            'proposal_id' => null,
        ]);
    }

    private function money(float $expected): \Closure
    {
        return fn ($actual) => abs((float) $actual - $expected) < 0.005;
    }

    public static function personalTabRoles(): array
    {
        // Every role whose dashboard is the Pessoal tab (config lf.role_reference
        // => 'people', and the CEO, whose empty reference also renders it): they
        // all read the same bar from DashboardController::index.
        return [
            'Consultor' => ['Consultant'],
            'Diretor de Equipa' => ['TeamDirector'],
            'Diretor de Distrito Júnior' => ['JuniorDistrictDirector'],
            'Coordenador' => ['Coordinator'],
            'Coordenador Nacional' => ['NationalCoordinator'],
            'CEO' => ['CEO'],
        ];
    }

    #[DataProvider('personalTabRoles')]
    public function test_funding_target_counts_the_last_twelve_rolling_months(string $role): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-15 10:00:00'));

        $viewer = $this->userWithRole($role);
        $other = $this->userWithRole('Consultant');

        // Counted: last November (the calendar year would drop it) …
        $this->deed($viewer, '2025-11-20', 10000);
        // … today …
        $this->deed($viewer, '2026-09-15', 1000);
        // … and the first day of the window.
        $this->deed($viewer, '2025-09-16', 100);
        // Not counted: exactly one year ago (its year is over) …
        $this->deed($viewer, '2025-09-15', 20000);
        // … 13 months ago …
        $this->deed($viewer, '2025-08-15', 40000);
        // … and someone else's deed inside the window.
        $this->deed($other, '2026-01-10', 800000);

        $this->actingAs($viewer)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('resultados.funding.current', $this->money(11100.0))
            ->where('resultados.funding.from', '2025-09-16')
        );
    }

    public function test_the_window_does_not_reset_on_the_first_of_january(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-02 09:00:00'));

        $viewer = $this->userWithRole('Consultant');
        $this->deed($viewer, '2026-12-20', 5000);
        $this->deed($viewer, '2026-01-02', 300);   // exactly a year ago: out
        $this->deed($viewer, '2026-01-03', 70);    // first day of the window: in

        $this->actingAs($viewer)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('resultados.funding.current', $this->money(5070.0))
            ->where('resultados.funding.from', '2026-01-03')
        );
    }

    public function test_on_the_29th_of_february_the_window_starts_on_the_1st_of_march(): void
    {
        // subYear() would overflow 29/02/2028 into 01/03/2027 and start the
        // window on 02/03/2027, losing a day.
        Carbon::setTestNow(Carbon::parse('2028-02-29 12:00:00'));

        $this->assertSame('2027-03-01', DashboardController::fundingTargetWindowStart()->toDateString());

        $viewer = $this->userWithRole('Consultant');
        $this->deed($viewer, '2027-03-01', 400);
        $this->deed($viewer, '2027-02-28', 9000);

        $this->actingAs($viewer)->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('resultados.funding.current', $this->money(400.0))
            ->where('resultados.funding.from', '2027-03-01')
        );
    }
}
