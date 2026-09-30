<?php

namespace Tests\Feature\Mida;

use App\Services\Mida\MidaNavigation;
use App\Services\Mida\MidaSystemPrompt;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * LF-100271 (validação de 29/09 na 39523dcfb): o mapa da plataforma no prompt
 * da Mida indicava /propostas/rever — que não existe — a todos os perfis, e
 * «abre o simulador de crédito» ia para /processos por não haver destino.
 */
class MidaPlatformMapTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    /** @return list<string> os caminhos que o mapa indica, com {id} normalizado */
    private function mapPaths(string $map): array
    {
        preg_match_all('#(?<![\w/])/[a-z][a-z0-9\-/{}]*#', $map, $m);

        return array_values(array_unique(array_map(fn ($p) => rtrim($p, '/'), $m[0])));
    }

    /** @return list<string> URIs GET registadas, com os parâmetros reduzidos a {} */
    private function getRoutes(): array
    {
        $uris = [];
        foreach (Route::getRoutes() as $route) {
            if (in_array('GET', $route->methods(), true)) {
                $uris[] = '/' . ltrim(preg_replace('/\{[^}]+\}/', '{}', $route->uri()), '/');
            }
        }

        return $uris;
    }

    public function test_every_path_in_the_map_is_a_real_get_route(): void
    {
        $paths = $this->mapPaths(MidaSystemPrompt::PLATFORM_MAP . MidaSystemPrompt::REVIEW_PROPOSALS_ENTRY);
        $this->assertContains('/comissoes', $paths);
        $this->assertContains('/proposta/revisao', $paths);
        $this->assertGreaterThan(15, count($paths));

        $routes = $this->getRoutes();
        foreach ($paths as $path) {
            $this->assertContains(preg_replace('/\{[^}]+\}/', '{}', $path), $routes, "O mapa da Mida indica {$path}, que não é uma rota GET.");
        }
    }

    public function test_review_proposals_is_only_in_the_map_of_roles_the_route_admits(): void
    {
        $prompt = fn (string $role, bool $insurance = true) => MidaSystemPrompt::build(
            tap(MidaEvalGrader::fakeUser($role), fn ($u) => $u->forceFill(['can_access_insurance' => $insurance])),
            [],
            '',
        );

        $this->assertStringContainsString('/proposta/revisao', $prompt('Consultant'));
        $this->assertStringContainsString('/proposta/revisao', $prompt('Coordinator'));
        $this->assertStringNotContainsString('/proposta/revisao', $prompt('NationalCoordinator'));
        $this->assertStringNotContainsString('/proposta/revisao', $prompt('OperationsDirector'));
        $this->assertStringNotContainsString('/proposta/revisao', $prompt('Consultant', false));
        $this->assertStringNotContainsString('/propostas/rever', $prompt('Consultant'));

        // /apolices redirige para a mesma página (PolicyController): também não
        // pode chegar a quem a rota recusa. A âncora é o Consultant.
        $alias = '#(?<![\w-])/apolices(?![\w/-])#';
        $this->assertMatchesRegularExpression($alias, $prompt('Consultant'));
        $this->assertDoesNotMatchRegularExpression($alias, $prompt('NationalCoordinator'));
        $this->assertDoesNotMatchRegularExpression($alias, $prompt('OperationsDirector'));
        $this->assertDoesNotMatchRegularExpression($alias, $prompt('Consultant', false));
    }

    public function test_the_credit_simulator_is_a_destination_of_its_own(): void
    {
        $navigation = app(MidaNavigation::class);
        $this->assertSame(['destination' => 'processes'], $navigation->explicitCommand('abre os processos de crédito'));
        $this->assertSame(['destination' => 'credit_simulator'], $navigation->explicitCommand('abre o simulador de crédito'));
        $this->assertSame(['destination' => 'credit_simulator'], $navigation->explicitCommand('Mida, abre o simulador de crédito habitação, por favor'));
        // «o simulador» sozinho também pode ser o de seguros: fica para o modelo.
        $this->assertNull($navigation->explicitCommand('abre o simulador'));

        $user = MidaEvalGrader::fakeUser('MarketingDirector');
        $user->forceFill(['email_verified_at' => now()]);
        $result = $navigation->resolve(['destination' => 'credit_simulator'], $user);
        $this->assertSame('/simulador-credito', $result['navigation']['url'] ?? null);

        // Revisão C do #474: 402 de 407 contas em dev não têm email confirmado e
        // a rota abre-lhes na mesma (User não implementa MustVerifyEmail). A
        // Mida não pode recusar o que a plataforma deixa abrir.
        $unverified = MidaEvalGrader::fakeUser('Consultant');
        $unverified->forceFill(['email_verified_at' => null]);
        $this->assertSame('/simulador-credito',
            $navigation->resolve(['destination' => 'credit_simulator'], $unverified)['navigation']['url'] ?? null);
    }

    /**
     * A premissa das duas decisões acima, medida na rota e não lida no código:
     * uma conta sem email confirmado abre /leads e /simulador-credito. Se um
     * dia o User passar a implementar MustVerifyEmail, este teste fica vermelho
     * e a Mida tem de voltar a exigir o email nesses dois destinos.
     */
    public function test_the_verified_middleware_does_not_stop_an_unconfirmed_account(): void
    {
        // O LeadController consulta outros papéis pelo nome: têm de existir.
        foreach ([...MidaEvalGrader::ALL_ROLES, 'CreditTeamManager'] as $role) {
            \Spatie\Permission\Models\Role::findOrCreate($role, 'web');
        }
        $user = \App\Models\User::factory()->create(['email_verified_at' => null]);
        $user->assignRole('Consultant');
        $this->assertFalse($user->hasVerifiedEmail());

        $this->actingAs($user)->get(route('credit-simulator.internal'))->assertOk();
        $this->actingAs($user)->get(route('leads.index'))->assertOk();
    }
}
