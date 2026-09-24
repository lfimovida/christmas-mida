<?php

namespace Tests\Feature\Mida;

use App\Models\BusinessSector;
use App\Models\User;
use App\Services\Mida\MidaNavigation;
use App\Support\ReviewProposalsAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100322: o destino «as apólices» da Mida abre /proposta/revisao. A Mida
 * tinha uma lista de papéis própria para esse destino, sem o
 * NationalCoordinator, que a rota aceita desde a LF-1374: o Coordenador
 * Nacional ouvia «Não tem acesso» a uma página onde a plataforma o deixa
 * entrar. A regra (memória do André, 21/09): a Mida segue o que a plataforma
 * OFERECE ao papel — aqui, ReviewProposalsAccess, a fonte da rota e do cartão.
 *
 * NOTA: precisa de MySQL (as migrações são MySQL-only).
 */
class MidaReviewProposalsDestinationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // O ecrã de revisão lê os estados do sector «insurances».
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
    }

    private function userWithRole(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /** O pedido em linguagem natural, pelo mesmo caminho que o chat usa. */
    private function ask(User $user): array
    {
        $navigation = app(MidaNavigation::class);
        $command = $navigation->explicitCommand('Abre as apólices');
        $this->assertSame(['destination' => 'policies'], $command);

        return $navigation->resolve($command, $user);
    }

    public function test_the_national_coordinator_is_offered_the_page_the_route_lets_them_into(): void
    {
        $user = $this->userWithRole('NationalCoordinator');
        // Âncora: a plataforma deixa-o entrar (rota e cartão).
        $this->assertTrue(ReviewProposalsAccess::allows($user));
        $this->get(route('proposal.review'))->assertStatus(302); // convidado: login
        $this->actingAs($user)->get(route('proposal.review'))->assertOk();

        $result = $this->ask($user);

        $this->assertTrue($result['ok'], $result['content']);
        $this->assertSame(route('proposal.review', ['view' => 'policies'], false), $result['navigation']['url']);
    }

    public function test_a_role_the_route_refuses_is_refused_by_the_mida_too(): void
    {
        $user = $this->userWithRole('OperationsDirector');
        $this->assertFalse(ReviewProposalsAccess::allows($user));
        $this->actingAs($user)->get(route('proposal.review'))->assertNotFound();

        $result = $this->ask($user);

        $this->assertFalse($result['ok']);
        $this->assertArrayNotHasKey('navigation', $result);
        $this->assertStringContainsString('Não tem acesso', $result['content']);
    }

    /** Para cada papel, a Mida diz o mesmo que a fonte da rota — nenhuma lista paralela. */
    public function test_the_mida_matches_the_route_for_every_role(): void
    {
        $roles = array_unique(array_merge(ReviewProposalsAccess::ROLES, [
            'SuperAdmin', 'OperationsDirector', 'MarketingDirector', 'CreditManager', 'RealEstateAgent',
        ]));
        $offered = 0;
        foreach ($roles as $role) {
            $user = $this->userWithRole($role);
            $result = $this->ask($user);
            $this->assertSame(ReviewProposalsAccess::allows($user), $result['ok'], $role);
            $offered += $result['ok'] ? 1 : 0;
        }
        $this->assertSame(count(ReviewProposalsAccess::ROLES), $offered);
    }
}
