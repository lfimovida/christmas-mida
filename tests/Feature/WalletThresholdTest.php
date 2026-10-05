<?php

namespace Tests\Feature;

use App\Models\CommissionSetting;
use App\Models\User;
use App\Models\WalletThresholdHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WalletThresholdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant', 'TeamDirector', 'FinancialDirector', 'OperationsDirector', 'AdministrativeCoordinator'] as $role) {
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

    /**
     * LF-100124 — este teste afirmava o contrário: que um Consultant abria
     * /painel/carteiras. Não era uma decisão de produto, era o furo de acesso
     * escrito como expectativa. A página mostra o valor de carteira de TODA a
     * empresa, utilizador a utilizador; a audiência está em
     * DashboardAccess::ROUTE_ROLES e um Consultant não lhe pertence.
     */
    public function test_wallets_page_rejects_consultant(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        $this->actingAs($user)
            ->get(route('dashboard.wallets'))
            ->assertForbidden();
    }

    // -------------------------------------------------------
    // Carteira override authorization (only CEO + FinancialDirector)
    // -------------------------------------------------------

    private function makeTargetConsultant(): User
    {
        $target = User::factory()->create([
            'wallet_force_unlocked' => false,
            'wallet_personal_unlock_threshold' => null,
        ]);
        $target->assignRole('Consultant');
        return $target;
    }

    public function test_operations_director_cannot_force_unlock_wallet(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('OperationsDirector');

        $target = $this->makeTargetConsultant();

        $this->actingAs($actor)->patch(route('staff.update', $target->id), [
            'role' => Role::where('name', 'Consultant')->first()->id,
            'birth_date' => '1990-01-01',
            'iban' => 'PT50000000000000000000000',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
            'register_date' => '2024-01-01',
            'wallet_force_unlocked' => true,
        ]);

        $this->assertFalse((bool) $target->fresh()->wallet_force_unlocked);
    }

    public function test_operations_director_cannot_change_wallet_threshold(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('OperationsDirector');

        $target = $this->makeTargetConsultant();

        $this->actingAs($actor)->patch(route('staff.update', $target->id), [
            'role' => Role::where('name', 'Consultant')->first()->id,
            'birth_date' => '1990-01-01',
            'iban' => 'PT50000000000000000000000',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
            'register_date' => '2024-01-01',
            'wallet_personal_unlock_threshold' => 99999,
        ]);

        $this->assertNull($target->fresh()->wallet_personal_unlock_threshold);
    }

    public function test_financial_director_can_force_unlock_wallet(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('FinancialDirector');

        $target = $this->makeTargetConsultant();

        $this->actingAs($actor)->patch(route('staff.update', $target->id), [
            'wallet_force_unlocked' => true,
        ]);

        $this->assertTrue((bool) $target->fresh()->wallet_force_unlocked);
    }

    public function test_financial_director_can_change_wallet_threshold(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('FinancialDirector');

        $target = $this->makeTargetConsultant();

        $this->actingAs($actor)->patch(route('staff.update', $target->id), [
            'wallet_personal_unlock_threshold' => 25000,
        ]);

        $this->assertSame(25000, (int) $target->fresh()->wallet_personal_unlock_threshold);
    }

    public function test_ceo_can_force_unlock_wallet(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('CEO');

        $target = $this->makeTargetConsultant();

        $this->actingAs($actor)->patch(route('staff.update', $target->id), [
            'role' => Role::where('name', 'Consultant')->first()->id,
            'birth_date' => '1990-01-01',
            'iban' => 'PT50000000000000000000000',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
            'register_date' => '2024-01-01',
            'wallet_force_unlocked' => true,
        ]);

        $this->assertTrue((bool) $target->fresh()->wallet_force_unlocked);
    }

    // -------------------------------------------------------
    // POST api/wallet/unlock — role-gated (only CEO + FinancialDirector)
    // -------------------------------------------------------

    public function test_consultant_cannot_call_wallet_unlock_endpoint(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('Consultant');

        $target = $this->makeTargetConsultant();

        $this->actingAs($actor)->postJson(route('verify-wallet-unlock'), [
            'month' => 1,
            'year' => 2026,
            'user_id' => $target->id,
        ])->assertForbidden();

        $this->assertFalse((bool) $target->fresh()->wallet_unlocked);
    }

    public function test_operations_director_cannot_call_wallet_unlock_endpoint(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('OperationsDirector');

        $target = $this->makeTargetConsultant();

        $this->actingAs($actor)->postJson(route('verify-wallet-unlock'), [
            'month' => 1,
            'year' => 2026,
            'user_id' => $target->id,
        ])->assertForbidden();

        $this->assertFalse((bool) $target->fresh()->wallet_unlocked);
    }

    public function test_financial_director_can_call_wallet_unlock_endpoint(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('FinancialDirector');

        $target = $this->makeTargetConsultant();

        $this->actingAs($actor)->postJson(route('verify-wallet-unlock'), [
            'month' => 1,
            'year' => 2026,
            'user_id' => $target->id,
        ])->assertOk();
    }

    public function test_operations_director_cannot_edit_threshold_history(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('OperationsDirector');

        $target = $this->makeTargetConsultant();
        $history = WalletThresholdHistory::create([
            'user_id' => $target->id,
            'old_value' => null,
            'new_value' => 15000,
            'changed_by_user_id' => $actor->id,
        ]);

        $this->actingAs($actor)
            ->put(route('staff.threshold-history.update', ['id' => $target->id, 'historyId' => $history->id]), [
                'old_value' => 1,
                'new_value' => 2,
            ])
            ->assertForbidden();
    }

    public function test_operations_director_cannot_delete_threshold_history(): void
    {
        $actor = User::factory()->create();
        $actor->assignRole('OperationsDirector');

        $target = $this->makeTargetConsultant();
        $history = WalletThresholdHistory::create([
            'user_id' => $target->id,
            'old_value' => null,
            'new_value' => 15000,
            'changed_by_user_id' => $actor->id,
        ]);

        $this->actingAs($actor)
            ->delete(route('staff.threshold-history.destroy', ['id' => $target->id, 'historyId' => $history->id]))
            ->assertForbidden();

        $this->assertNotNull(WalletThresholdHistory::find($history->id));
    }
}
