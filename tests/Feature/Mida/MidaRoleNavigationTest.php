<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

class MidaRoleNavigationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The shared eval fixture on purpose: it answers getRoleNames() only, so a
     * guard that reaches for hasRole()/hasAnyRole() (the roles table) shows up
     * here instead of only in MidaChatLoopTest (review of #458).
     */
    private function user(string $role, bool $insurance = true): User
    {
        $user = MidaEvalGrader::fakeUser($role);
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

    /**
     * LF-100512 — «Reuniões da Mida»: a Mida só oferece o painel a quem o menu
     * o oferece (MidaMeetingAccess; por omissão CEO e SuperAdmin).
     * O alargamento pela definição está em MidaMeetingsTest.
     */
    public function test_mida_meetings_follow_the_access_setting(): void
    {
        $this->assertSame('/mida/reunioes', $this->url('mida_meetings', $this->user('CEO')));
        $this->assertSame('/mida/reunioes', $this->url('mida_meetings', $this->user('SuperAdmin')));
        foreach (['Consultant', 'CreditManager', 'MarketingDirector'] as $role) {
            $this->assertNull($this->url('mida_meetings', $this->user($role)), $role);
        }
        $this->assertSame(['destination' => 'mida_meetings'],
            app(MidaNavigation::class)->explicitCommand('Abre as reuniões da Mida'));
    }

    public function test_mida_finance_is_independent_and_limited_to_finance_roles(): void
    {
        foreach (['CEO', 'SuperAdmin'] as $role) {
            $this->assertSame('/mida/financeiro', $this->url('mida_finance', $this->user($role)), $role);
        }
        foreach (['Consultant', 'CreditManager', 'MarketingDirector'] as $role) {
            $this->assertNull($this->url('mida_finance', $this->user($role)), $role);
        }
    }

    /**
     * LF-1132 — «WhatsApp por associar»: a Mida oferece a página a exatamente
     * os papéis do `role:` da rota (e do contador no menu), lidos pelos nomes.
     */
    public function test_whatsapp_unmatched_follows_the_route_roles(): void
    {
        $roles = \App\Support\RouteRoleGate::roleLists('whatsapp-unmatched.index')[0];
        $this->assertEqualsCanonicalizing(['CreditManager', 'CEO'], $roles);
        foreach (['CreditManager', 'CEO', 'CreditTeamManager', 'Consultant', 'SuperAdmin', 'FinancialDirector', 'Coordinator'] as $role) {
            $expected = in_array($role, $roles, true) ? '/whatsapp/por-associar' : null;
            $this->assertSame($expected, $this->url('whatsapp_unmatched', $this->user($role)), $role);
        }
        $this->assertSame(['destination' => 'whatsapp_unmatched'],
            app(MidaNavigation::class)->explicitCommand('Abre as mensagens WhatsApp por associar'));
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

    /**
     * «Apólices em Risco» é oferecida pelo cartão da página inicial E pelos
     * atalhos «Navegar por objetivo» do /painel (DashboardObjectiveShortcuts):
     * o MarketingDirector, o Coordenador Nacional e o Formador têm-na no painel.
     * Só os papéis cujo /painel redirige para outro painel ficam de fora.
     */
    public function test_at_risk_policies_follow_the_card_the_dashboard_and_insurance_flag(): void
    {
        foreach (['CEO', 'SuperAdmin', 'FinancialDirector', 'Consultant', 'JuniorDistrictDirector', 'TeamDirector',
            'MarketingDirector', 'NationalCoordinator', 'Trainer', 'CreditTeamManager'] as $role) {
            $this->assertSame('/lembretes/apolices-em-risco', $this->url('at_risk_policies', $this->user($role)), $role);
        }
        foreach (['CreditManager', 'AdministrativeCoordinator'] as $role) {
            $this->assertNull($this->url('at_risk_policies', $this->user($role)), $role);
        }
        // A rota exige a área de seguros; o atalho do painel não a verifica, a Mida sim.
        $this->assertNull($this->url('at_risk_policies', $this->user('Consultant', false)));
        $this->assertNull($this->url('at_risk_policies', $this->user('MarketingDirector', false)));
    }

    public function test_commissions_follow_the_card_for_each_role(): void
    {
        foreach (['CEO', 'FinancialDirector'] as $role) {
            $this->assertSame('/comissoes/financeira', $this->url('commissions', $this->user($role)), $role);
            $this->assertSame('/comissoes/financeira?start_date=2026-09-01&end_date=2026-09-30',
                $this->url('monthly_receipts', $this->user($role), ['month' => 9, 'year' => 2026]), $role);
        }
        // LF-1472: Coordenador, Coordenador Nacional e Diretor de Operações ganharam o cartão.
        foreach (['Consultant', 'Coordinator', 'CreditTeamManager', 'JuniorDistrictDirector', 'NationalCoordinator', 'OperationsDirector', 'TeamDirector', 'Trainee'] as $role) {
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
        // LF-1503 — o Coordenador Nacional voltou a «Rever Propostas».
        $this->assertSame('/proposta/revisao?view=policies', $this->url('policies', $this->user('NationalCoordinator')));
        $this->assertNull($this->url('policies', $this->user('OperationsDirector')));
        $this->assertNull($this->url('policies', $this->user('Consultant', false)));
        $this->assertSame('/notificacoes', $this->url('notifications', $this->user('MarketingDirector')));
    }
}
