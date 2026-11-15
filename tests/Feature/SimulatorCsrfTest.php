<?php

namespace Tests\Feature;

use App\Models\Simulation;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-100657 (auditoria #46) — os simuladores autenticados estavam na lista de
 * exceções do CSRF «para API/testes». Correm com a sessão do colaborador,
 * chamam a Real Vida com o token da empresa e gravam uma Simulation em nome
 * dele: uma página de terceiros podia submeter o formulário (só o SameSite do
 * cookie o travava). Agora validam o token como qualquer outra escrita.
 *
 * O Laravel desliga o CSRF nos testes (runningUnitTests); aqui liga-se de
 * novo para estes pedidos.
 */
class SimulatorCsrfTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public static function authenticatedSimulators(): array
    {
        return [
            'vida pleno' => ['simulate-vp'],
            'vida habitação' => ['simulate-vh'],
            'saúde' => ['simulate-health'],
            'acidentes pessoais' => ['simulate-personal-accidents'],
        ];
    }

    #[DataProvider('authenticatedSimulators')]
    public function test_an_authenticated_simulator_post_without_a_csrf_token_is_refused(string $routeName): void
    {
        $this->fakeRealVida();
        $staff = User::factory()->create(['can_access_insurance' => true]);

        // Um formulário de outra origem: form-encoded, sem _token nem cabeçalho.
        $this->actingAs($staff)
            ->post(route($routeName), $this->vpPayload())
            ->assertStatus(419);

        $this->assertSame(0, Simulation::count());
        $this->assertRealVidaNotCalled();
    }

    public function test_with_the_session_token_the_staff_simulator_still_works(): void
    {
        // Âncora: o que o frontend faz (fetchWithCsrfRetry manda o token).
        $this->fakeRealVida();
        $staff = User::factory()->create(['can_access_insurance' => true]);

        $this->actingAs($staff)
            ->withSession(['_token' => 'tok-lf100657'])
            ->withHeader('X-CSRF-TOKEN', 'tok-lf100657')
            ->postJson(route('simulate-vp'), $this->vpPayload())
            ->assertOk();

        $this->assertSame(1, Simulation::where('user_id', $staff->id)->count());
    }

    public function test_the_public_simulators_stay_exempt(): void
    {
        // Âncora: o visitante anónimo não tem sessão para o token.
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload())->assertOk();
    }

    public function test_no_csrf_exception_falls_on_a_route_with_auth(): void
    {
        $middleware = $this->app->make(ValidateCsrfToken::class);
        $excepted = $middleware->getExcludedPaths();
        $this->assertNotEmpty($excepted);

        $offenders = [];
        foreach (Route::getRoutes() as $route) {
            if (! array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE'])) {
                continue;
            }

            $uri = $route->uri();
            $request = Request::create('/'.ltrim($uri, '/'), 'POST');
            $matches = false;
            foreach ($excepted as $pattern) {
                if ($pattern !== '/') {
                    $pattern = trim($pattern, '/');
                }
                if ($request->fullUrlIs($pattern) || $request->is($pattern)) {
                    $matches = true;
                    break;
                }
            }

            if ($matches && collect($route->gatherMiddleware())->contains(
                fn ($m) => is_string($m) && ($m === 'auth' || str_starts_with($m, 'auth:'))
            )) {
                $offenders[] = $uri;
            }
        }

        $this->assertSame([], $offenders, 'Rotas autenticadas isentas de CSRF: '.implode(', ', $offenders));
    }
}
