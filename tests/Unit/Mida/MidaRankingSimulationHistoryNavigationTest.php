<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaNavigation;
use App\Services\Mida\MidaToolRegistry;
use App\Models\User;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * LF-101039 — ronda de qualidade de 17/11 no DEV (3 papéis): sem destino
 * próprio no enum do navigate_platform, «em que lugar estou no ranking» abria
 * os recibos do mês (2 papéis em 3) e «as simulações que guardei» o simulador
 * de crédito (3 em 3); «as últimas notícias» eram as notificações do sino
 * (3 em 3). As guardas dos dois destinos novos são as do mapa (platformMap).
 * Sem base de dados: o fixture das avaliações só responde a getRoleNames().
 */
class MidaRankingSimulationHistoryNavigationTest extends TestCase
{
    private function user(string $role, bool $insurance = true): User
    {
        $user = MidaEvalGrader::fakeUser($role);
        $user->forceFill(['email_verified_at' => now(), 'can_access_insurance' => $insurance]);

        return $user;
    }

    private function url(string $destination, User $user): ?string
    {
        return app(MidaNavigation::class)->resolve(['destination' => $destination], $user)['navigation']['url'] ?? null;
    }

    public function test_ranking_and_simulation_history_open_with_the_map_guards(): void
    {
        foreach (['Consultant', 'CreditTeamManager', 'TeamDirector', 'CEO'] as $role) {
            $this->assertSame('/ranking', $this->url('ranking', $this->user($role)), $role);
            $this->assertSame('/simulacoes/historico', $this->url('simulation_history', $this->user($role)), $role);
        }
        // A rota /ranking tem `national-coordinator.blocked` e o mapa não lha dá.
        $this->assertNull($this->url('ranking', $this->user('NationalCoordinator')));
        // LF-1404 — o histórico é aberto a todos, também sem a área de seguros.
        $this->assertSame('/simulacoes/historico', $this->url('simulation_history', $this->user('NationalCoordinator')));
        $this->assertSame('/simulacoes/historico', $this->url('simulation_history', $this->user('Consultant', false)));
    }

    public function test_the_user_can_name_them(): void
    {
        $nav = app(MidaNavigation::class);
        $this->assertSame(['destination' => 'ranking'], $nav->explicitCommand('Abre o ranking'));
        $this->assertSame(['destination' => 'simulation_history'], $nav->explicitCommand('Abre o histórico de simulações'));
    }

    public function test_tool_texts_forbid_the_neighbour_page_and_notifications_as_news(): void
    {
        $defs = collect(app(MidaToolRegistry::class)->definitionsForUser($this->user('Consultant')))
            ->keyBy(fn ($d) => $d['function']['name'] ?? $d['name'] ?? '');
        $nav = $defs['navigate_platform']['function'] ?? $defs['navigate_platform'];
        $this->assertContains('ranking', $nav['parameters']['properties']['destination']['enum']);
        $this->assertContains('simulation_history', $nav['parameters']['properties']['destination']['enum']);
        $this->assertStringContainsString('NÃO abra outra parecida', $nav['description']);
        $notifications = $defs['list_notifications']['function'] ?? $defs['list_notifications'];
        $this->assertStringContainsString('NÃO são notícias publicadas', $notifications['description']);
    }
}
