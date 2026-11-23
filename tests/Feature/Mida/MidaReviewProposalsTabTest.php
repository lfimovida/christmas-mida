<?php

namespace Tests\Feature\Mida;

use App\Services\Mida\MidaNavigation;
use App\Support\ReviewProposalsAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * LF-101046 — ronda Chrome 17/11 no DEV, designer+coordenador: «Abre as
 * propostas para rever» → «A abrir as apólices…» (/proposta/revisao?view=policies,
 * o separador APÓLICES). O separador PROPOSTAS é a mesma rota sem `view`.
 */
class MidaReviewProposalsTabTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role, bool $insurance = true)
    {
        $user = MidaEvalGrader::fakeUser($role);
        $user->forceFill(['email_verified_at' => now(), 'can_access_insurance' => $insurance]);

        return $user;
    }

    private function url(string $destination, $user): ?string
    {
        return app(MidaNavigation::class)->resolve(['destination' => $destination], $user)['navigation']['url'] ?? null;
    }

    public function test_the_proposals_tab_opens_without_the_policies_view(): void
    {
        $url = $this->url('review_proposals', $this->user('NationalCoordinator'));
        $this->assertSame('/proposta/revisao', $url);
        $this->assertStringContainsString('view=policies', (string) $this->url('policies', $this->user('NationalCoordinator')));
    }

    public function test_the_gates_are_the_policies_gates(): void
    {
        foreach (['NationalCoordinator', 'Consultant', 'FinancialDirector', 'MarketingDirector', 'CreditManager', 'RealEstateAgent'] as $role) {
            foreach ([true, false] as $insurance) {
                $user = $this->user($role, $insurance);
                $this->assertSame($this->url('policies', $user) !== null, $this->url('review_proposals', $user) !== null, "$role insurance=".(int) $insurance);
                $this->assertSame(ReviewProposalsAccess::allows($user), $this->url('review_proposals', $user) !== null, "$role insurance=".(int) $insurance);
            }
        }
    }

    public function test_the_spoken_name_is_an_explicit_command_and_policies_still_are(): void
    {
        $navigation = app(MidaNavigation::class);
        foreach (['Abre as propostas para rever', 'abre rever propostas', 'mostra as propostas por rever'] as $text) {
            $this->assertSame(['destination' => 'review_proposals'], $navigation->explicitCommand($text), $text);
        }
        $this->assertSame(['destination' => 'policies'], $navigation->explicitCommand('Abre as apólices'));
    }
}
