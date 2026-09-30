<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MidaHomepageAudienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_homepage_card_audience_and_mida_navigation_agree(): void
    {
        foreach ([
            ['Consultant', true, true, true],
            ['Consultant', false, false, true],
            ['MarketingDirector', true, false, false],
            ['CEO', true, true, false],
            ['FinancialDirector', true, true, false],
            ['SuperAdmin', true, true, false],
        ] as [$role, $insurance, $atRisk, $personalCommissions]) {
            Role::findOrCreate($role, 'web');
            $user = User::factory()->create([
                'email_verified_at' => now(),
                'can_access_insurance' => $insurance,
            ]);
            $user->assignRole($role);

            $response = $this->actingAs($user)->get(route('homepage'));
            $response->assertOk();
            $response->assertInertia(fn (Assert $page) => $page
                ->where('homepageNavigation.atRiskPolicies', $atRisk)
                ->where('homepageNavigation.personalCommissions', $personalCommissions));

            $navigation = app(MidaNavigation::class);
            // Mida também segue os atalhos do /painel (DashboardObjectiveShortcuts):
            // o MarketingDirector não tem o cartão mas tem o atalho.
            $this->assertSame($atRisk || ($insurance && $role === 'MarketingDirector'),
                $navigation->resolve(['destination' => 'at_risk_policies'], $user)['ok'], $role);
            $this->assertSame($personalCommissions || in_array($role, ['CEO', 'FinancialDirector'], true),
                $navigation->resolve(['destination' => 'commissions'], $user)['ok'], $role);
        }
    }
}
