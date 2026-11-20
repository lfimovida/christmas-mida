<?php

namespace Tests\Feature\Mida;

use App\Http\Controllers\RealEstateAgentController;
use App\Models\User;
use App\Services\Mida\MidaSystemPrompt;
use Tests\Fixtures\MidaEvalGrader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-101041 — ronda de qualidade 17/11 no DEV com as contas novas
 * designer+imobiliario(-agente): «tenho leads de imobiliário por tratar?» →
 * «não tem acesso ao Centro de Leads… só depois de ser convertido em
 * consultor». O painel do agente (/agente-imobiliario/leads, LF-100326) não
 * estava no mapa. O fixture das avaliações só responde a getRoleNames(); a BD é para as
 * definições que o mapa lê (MidaMeetingAccess).
 */
class MidaRealEstateAgentPanelMapTest extends TestCase
{
    use RefreshDatabase;

    private function map(string $role): string
    {
        $user = MidaEvalGrader::fakeUser($role);
        $user->forceFill(['email_verified_at' => now(), 'can_access_insurance' => false]);

        return MidaSystemPrompt::platformMap($user);
    }

    public function test_the_route_viewer_roles_get_the_agent_panel_and_only_they_do(): void
    {
        foreach (RealEstateAgentController::VIEWER_ROLES as $role) {
            $map = $this->map($role);
            $this->assertStringContainsString('/agente-imobiliario/leads', $map, $role);
            $this->assertStringContainsString('/agente-imobiliario/estatisticas', $map, $role);
        }
        foreach (['Consultant', 'CreditManager', 'MarketingDirector', 'CEO'] as $role) {
            if (in_array($role, RealEstateAgentController::VIEWER_ROLES, true)) {
                continue;
            }
            $this->assertStringNotContainsString('/agente-imobiliario', $this->map($role), $role);
        }
    }

    public function test_only_the_agent_is_told_it_can_edit(): void
    {
        $this->assertStringContainsString('do próprio: criar, editar e apagar', $this->map('RealEstateAgent'));
        $this->assertStringContainsString('dos agentes, só leitura', $this->map('RealEstateManager'));
    }
}
