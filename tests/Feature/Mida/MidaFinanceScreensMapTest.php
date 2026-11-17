<?php

namespace Tests\Feature\Mida;

use App\Http\Middleware\DashboardAccess;
use App\Services\Mida\MidaSystemPrompt;
use App\Support\AccountingAccess;
use App\Support\RouteRoleGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * LF-101047 — ronda Chrome 17/11 no DEV, designer+financeiro: «onde vejo os
 * financiamentos escriturados?» → mandado para os Processos de Crédito. O mapa
 * não tinha 10 dos ecrãs que a página inicial da direção financeira mostra.
 * Os papéis vêm das rotas, nunca de uma cópia. O fixture só responde a
 * getRoleNames(); a BD é para as definições que o mapa lê.
 */
class MidaFinanceScreensMapTest extends TestCase
{
    use RefreshDatabase;

    private const ROLE_ROUTES = [
        'financial.escriturados' => '/financeira/escriturados',
        'payments.consultant' => '/pagamentos/consultor',
        'payments.internal' => '/pagamentos/interno',
        'consultant-contracts.index' => '/painel/consulta-contratos',
        'commissions.generate' => '/comissoes/gerar',
        'admin.commission-settings.index' => '/admin/definicoes-comissoes',
        'pdeads.eligible' => '/financeira/pdeads-elegiveis',
        'rvs.sync' => '/rvs/sincronizacao',
    ];

    private const ROLES = ['CEO', 'SuperAdmin', 'FinancialDirector', 'OperationsDirector', 'AdministrativeCoordinator',
        'Consultant', 'TeamDirector', 'CreditManager', 'MarketingDirector', 'NationalCoordinator', 'Trainee'];

    private function map(string $role): string
    {
        $user = MidaEvalGrader::fakeUser($role);
        $user->forceFill(['email_verified_at' => now(), 'can_access_insurance' => true]);

        return MidaSystemPrompt::platformMap($user);
    }

    private static function admits(string $route, string $role): bool
    {
        $lists = RouteRoleGate::roleLists($route);
        foreach ($lists as $roles) {
            if (! in_array($role, $roles, true)) {
                return false;
            }
        }

        return $lists !== [];
    }

    public function test_each_role_route_line_follows_its_route(): void
    {
        foreach (self::ROLE_ROUTES as $route => $path) {
            $this->assertNotSame([], RouteRoleGate::roleLists($route), "$route has a role: list");
        }
        foreach (self::ROLES as $role) {
            $map = $this->map($role);
            foreach (self::ROLE_ROUTES as $route => $path) {
                $this->assertSame(self::admits($route, $role), str_contains($map, $path.' ') || str_contains($map, $path.'.') || str_contains($map, $path.' ('), "$role $path");
            }
        }
        $this->assertStringContainsString('/financeira/escriturados', $this->map('FinancialDirector'));
    }

    public function test_expenses_follow_the_dashboard_rule(): void
    {
        config(['features.accounting' => true]);
        foreach (self::ROLES as $role) {
            $user = MidaEvalGrader::fakeUser($role);
            $user->forceFill(['email_verified_at' => now(), 'can_access_insurance' => true]);
            $map = MidaSystemPrompt::platformMap($user);
            $this->assertSame(in_array($role, DashboardAccess::ROUTE_ROLES['dashboard.expenses'], true), str_contains($map, '/painel/despesas'), "$role despesas");
        }
        $this->assertStringContainsString('/painel/despesas', $this->map('FinancialDirector'));
    }

    /** The map line and the route agree on a real user (roles table), not only the fixture. */
    public function test_accounting_line_matches_the_access_class_on_a_persisted_user(): void
    {
        config(['features.accounting' => true]);
        foreach (['FinancialDirector', 'CEO', 'Consultant', 'TeamDirector'] as $role) {
            \Spatie\Permission\Models\Role::findOrCreate($role, 'web');
            $user = \App\Models\User::factory()->create(['email_verified_at' => now()]);
            $user->assignRole($role);
            $shown = str_contains(MidaSystemPrompt::platformMap($user->fresh()), '/contabilidade');
            $this->assertSame(AccountingAccess::allows($user), $shown, $role);
            $this->assertSame(in_array($role, ['FinancialDirector', 'CEO'], true), $shown, "$role (the card's audience on main)");
        }
        $director = \App\Models\User::factory()->create(['email_verified_at' => now()]);
        $director->assignRole('FinancialDirector');
        $this->assertStringContainsString('/contabilidade', MidaSystemPrompt::platformMap($director->fresh()));
        config(['features.accounting' => false]);
        $this->assertStringNotContainsString('/contabilidade', MidaSystemPrompt::platformMap($director->fresh()), 'flag off: no line');
    }
}
