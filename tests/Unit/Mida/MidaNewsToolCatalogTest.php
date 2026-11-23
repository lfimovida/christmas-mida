<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaToolRegistry;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * LF-101042 — quem recebe list_news: quem vê a banda «Novidades» (todos menos
 * o Formando, que o NewsController recusa, e o 3D Designer). Sem BD.
 */
class MidaNewsToolCatalogTest extends TestCase
{
    private function names(string $role): array
    {
        $user = MidaEvalGrader::fakeUser($role);
        $user->forceFill(['email_verified_at' => now(), 'can_access_insurance' => true]);

        return array_map(fn (array $d) => $d['function']['name'], app(MidaToolRegistry::class)->definitionsForUser($user));
    }

    public function test_everyone_who_sees_the_news_band_gets_the_tool_and_the_trainee_does_not(): void
    {
        foreach (['Consultant', 'CreditManager', 'TeamDirector', 'CEO', 'Trainer', 'RealEstateAgent'] as $role) {
            $this->assertContains('list_news', $this->names($role), $role);
        }
        $this->assertNotContains('list_news', $this->names('Trainee'));
    }
}
