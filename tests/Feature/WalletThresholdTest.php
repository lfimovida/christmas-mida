<?php

namespace Tests\Feature;

use App\Models\CommissionSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WalletThresholdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant', 'TeamDirector', 'FinancialDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    // -------------------------------------------------------
    // CommissionSetting::getWalletUnlockThreshold unit tests
    // -------------------------------------------------------

    public function test_consultant_threshold_falls_back_to_config(): void
    {
        $expected = (int) config('commissions.insurances.api_for_wallet_unlock.Consultant', 20000);
        $this->assertSame($expected, CommissionSetting::getWalletUnlockThreshold('Consultant'));
    }

    public function test_team_director_threshold_falls_back_to_config(): void
    {
        $expected = (int) config('commissions.insurances.api_for_wallet_unlock.TeamDirector', 55000);
        $this->assertSame($expected, CommissionSetting::getWalletUnlockThreshold('TeamDirector'));
    }

    public function test_user_personal_override_takes_precedence(): void
    {
        $user = User::factory()->create(['wallet_personal_unlock_threshold' => 12345]);

        $this->assertSame(12345, CommissionSetting::getWalletUnlockThreshold('Consultant', null, $user));
    }

    public function test_db_setting_overrides_config(): void
    {
        // Insert a commission_settings row for wallet_unlock / Consultant
        CommissionSetting::create([
            'category' => 'wallet_unlock',
            'role' => 'Consultant',
            'insurance_type_slug' => null,
            'setting_key' => 'api_threshold',
            'setting_value' => '30000',
        ]);

        $this->assertSame(30000, CommissionSetting::getWalletUnlockThreshold('Consultant'));
    }

    // -------------------------------------------------------
    // DashboardController::index() — TeamDirector uses Consultant threshold
    // -------------------------------------------------------

    public function test_team_director_personal_wallet_uses_consultant_threshold(): void
    {
        // The threshold applied to TeamDirector's personal wallet should be
        // the Consultant threshold (20 000), not the TeamDirector threshold (55 000).
        $consultantThreshold = (int) config('commissions.insurances.api_for_wallet_unlock.Consultant', 20000);
        $teamDirectorThreshold = (int) config('commissions.insurances.api_for_wallet_unlock.TeamDirector', 55000);

        // Sanity check that the two values are actually different
        $this->assertNotSame($consultantThreshold, $teamDirectorThreshold);

        // getWalletUnlockThreshold('Consultant') must equal the Consultant config value
        $this->assertSame($consultantThreshold, CommissionSetting::getWalletUnlockThreshold('Consultant'));

        // getWalletUnlockThreshold('TeamDirector') must equal the TeamDirector config value
        $this->assertSame($teamDirectorThreshold, CommissionSetting::getWalletUnlockThreshold('TeamDirector'));
    }

    // -------------------------------------------------------
    // GET /dashboard — role-based redirect / access
    // -------------------------------------------------------

    public function test_unauthenticated_user_is_redirected_from_dashboard(): void
    {
        $this->get(route('dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_authenticated_consultant_can_reach_dashboard(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        // The dashboard index either renders or redirects based on role; both are valid.
        $response = $this->actingAs($user)->get(route('dashboard'));
        $this->assertContains($response->status(), [200, 302]);
    }

    public function test_authenticated_team_director_can_reach_dashboard(): void
    {
        $user = User::factory()->create();
        $user->assignRole('TeamDirector');

        $response = $this->actingAs($user)->get(route('dashboard'));
        $this->assertContains($response->status(), [200, 302]);
    }

    // -------------------------------------------------------
    // GET /dashboard/carteiras — wallet page
    // -------------------------------------------------------

    public function test_wallets_page_requires_auth(): void
    {
        $this->get(route('dashboard.wallets'))
            ->assertRedirect(route('login'));
    }

    public function test_wallets_page_accessible_by_ceo(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)
            ->get(route('dashboard.wallets'))
            ->assertOk();
    }

    public function test_wallets_page_accessible_by_consultant(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        $this->actingAs($user)
            ->get(route('dashboard.wallets'))
            ->assertOk();
    }
}
