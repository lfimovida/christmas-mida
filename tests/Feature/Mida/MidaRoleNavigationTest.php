<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaNavigation;
use Illuminate\Support\Collection;
use Tests\TestCase;

class MidaRoleNavigationTest extends TestCase
{
    private function user(string $role, bool $insurance = true): User
    {
        $user = new class extends User
        {
            public string $testRole;

            public function getRoleNames(): Collection
            {
                return collect([$this->testRole]);
            }

            public function hasRole($roles, ?string $guard = null): bool
            {
                return in_array($this->testRole, (array) $roles, true);
            }

            public function hasAnyRole(...$roles): bool
            {
                return in_array($this->testRole, is_array($roles[0] ?? null) ? $roles[0] : $roles, true);
            }
        };
        $user->testRole = $role;
        $user->forceFill(['email_verified_at' => now(), 'can_access_insurance' => $insurance]);

        return $user;
    }

    private function url(string $destination, User $user, array $args = []): ?string
    {
        $result = app(MidaNavigation::class)->resolve(['destination' => $destination] + $args, $user);

        return $result['navigation']['url'] ?? null;
    }

    public function test_processes_follow_the_platform_access_rule(): void
    {
        foreach (['NorthCoordinator', 'SouthCoordinator'] as $role) {
            $this->assertSame('/processos', $this->url('processes', $this->user($role)), $role);
        }
        $this->assertNull($this->url('processes', $this->user('MarketingDirector')));
    }

    public function test_leads_use_the_effective_homepage_role(): void
    {
        foreach (['CEO', 'SuperAdmin', 'Consultant', 'NationalCoordinator'] as $role) {
            $this->assertSame('/leads', $this->url('leads', $this->user($role)), $role);
        }
        $this->assertNull($this->url('leads', $this->user('MarketingDirector')));
    }

    public function test_national_coordinator_cannot_open_generic_documents_or_calendar(): void
    {
        foreach (['documents', 'calendar'] as $destination) {
            $this->assertNull($this->url($destination, $this->user('NationalCoordinator')));
            $this->assertNull($this->url($destination, $this->user('RealEstateAgent')));
        }
        $this->assertSame('/documentos', $this->url('documents', $this->user('Consultant')));
        $this->assertSame('/calendario', $this->url('calendar', $this->user('Consultant')));
    }

    public function test_at_risk_policies_follow_the_card_and_insurance_flag(): void
    {
        foreach (['CEO', 'SuperAdmin', 'FinancialDirector', 'Consultant', 'JuniorDistrictDirector', 'TeamDirector'] as $role) {
            $this->assertSame('/lembretes/apolices-em-risco', $this->url('at_risk_policies', $this->user($role)), $role);
        }
        foreach (['MarketingDirector', 'CreditManager', 'NationalCoordinator', 'Trainer'] as $role) {
            $this->assertNull($this->url('at_risk_policies', $this->user($role)), $role);
        }
        $this->assertNull($this->url('at_risk_policies', $this->user('Consultant', false)));
    }

    public function test_commissions_follow_the_card_for_each_role(): void
    {
        foreach (['CEO', 'FinancialDirector'] as $role) {
            $this->assertSame('/comissoes/financeira', $this->url('commissions', $this->user($role)), $role);
            $this->assertSame('/comissoes/financeira?start_date=2026-09-01&end_date=2026-09-30',
                $this->url('monthly_receipts', $this->user($role), ['month' => 9, 'year' => 2026]), $role);
        }
        foreach (['Consultant', 'CreditTeamManager', 'JuniorDistrictDirector', 'TeamDirector', 'Trainee'] as $role) {
            $this->assertSame('/comissoes', $this->url('commissions', $this->user($role)), $role);
        }
        $this->assertSame('/comissoes?month=9&year=2026',
            $this->url('monthly_receipts', $this->user('Consultant'), ['month' => 9, 'year' => 2026]));
        foreach (['MarketingDirector', 'SuperAdmin', 'AcademyDirector'] as $role) {
            $this->assertNull($this->url('commissions', $this->user($role)), $role);
            $this->assertNull($this->url('monthly_receipts', $this->user($role)), $role);
        }
    }

    public function test_academy_roles_open_their_own_documents_and_calendar(): void
    {
        foreach ([
            'AcademyDirector' => ['/academia/documentos', '/academia/calendario'],
            'Trainer' => ['/academia/formador/documentos', '/academia/formador/calendario'],
            'Trainee' => ['/academia/meus-documentos', '/academia/meu-calendario'],
        ] as $role => [$documents, $calendar]) {
            $this->assertSame($documents, $this->url('documents', $this->user($role)), $role);
            $this->assertSame($calendar, $this->url('calendar', $this->user($role)), $role);
        }
    }

    public function test_existing_destinations_still_use_their_guards(): void
    {
        $this->assertSame('/proposta/revisao?view=policies', $this->url('policies', $this->user('Consultant')));
        $this->assertNull($this->url('policies', $this->user('NationalCoordinator')));
        $this->assertNull($this->url('policies', $this->user('Consultant', false)));
        $this->assertSame('/notificacoes', $this->url('notifications', $this->user('MarketingDirector')));
    }
}
