<?php

namespace Tests\Feature;

use App\Models\Simulation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-100649 (auditoria, leads #61, #62, #69) — os simuladores públicos:
 * as rotas de consulta anónimas sem limite e com login novo na Real Vida a
 * cada pedido; form_data a guardar o corpo inteiro do pedido; id da profissão
 * sem validação a entrar no URL da seguradora. A Real Vida nunca é chamada.
 */
class PublicSimulatorHardeningTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'services.real_vida.vp.username' => 'u',
            'services.real_vida.vp.password' => 'p',
        ]);
    }

    private function authCalls(): int
    {
        return Http::recorded(fn (ClientRequest $r) => str_contains($r->url(), 'authentication/authenticate'))->count();
    }

    public function test_question_lookup_is_throttled_per_ip(): void
    {
        $this->fakeRealVida(['*sims/apg/question/*' => Http::response([], 200)]);

        for ($i = 0; $i < 20; $i++) {
            $this->assertNotSame(429, $this->getJson('/simular/acidentes-pessoais/perguntas/5')->status(), "request {$i}");
        }

        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertStatus(429);
    }

    public function test_real_vida_token_is_fetched_once_for_two_lookups(): void
    {
        $this->fakeRealVida(['*sims/apg/question/*' => Http::response([], 200)]);

        $this->getJson('/simular/acidentes-pessoais/perguntas/5')->assertOk();
        $this->getJson('/simular/acidentes-pessoais/perguntas/6')->assertOk();

        $this->assertSame(1, $this->authCalls());
    }

    public function test_non_numeric_profession_id_is_a_404_and_never_reaches_the_insurer(): void
    {
        $this->fakeRealVida();

        $this->getJson('/simular/acidentes-pessoais/perguntas/abc')->assertNotFound();
        $this->getJson('/simular/acidentes-pessoais/perguntas/5..%2Fadmin')->assertNotFound();

        $this->assertRealVidaNotCalled();
    }

    public function test_public_simulation_stores_only_the_known_fields(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload([
            'lixo' => str_repeat('x', 50000),
            'outro' => ['a' => 1],
        ]))->assertOk();

        $stored = Simulation::firstOrFail()->form_data;
        $this->assertArrayNotHasKey('lixo', $stored);
        $this->assertArrayNotHasKey('outro', $stored);
        $this->assertSame(150000, $stored['capital']);
        $this->assertSame([0, 3], $stored['risks']);
    }

    public function test_public_personal_accidents_keeps_what_the_result_needs(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-personal-accidents-public'), $this->paPayload(['lixo' => 'x']))->assertOk();

        $simulation = Simulation::firstOrFail();
        $this->assertArrayNotHasKey('lixo', $simulation->form_data);
        $this->assertSame(77, $simulation->form_data['payment']);
        $this->assertNotNull($simulation->premium_total);
    }
}
