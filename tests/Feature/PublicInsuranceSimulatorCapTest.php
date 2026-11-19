<?php

namespace Tests\Feature;

use App\Http\Controllers\SimulateController;
use App\Models\Lead;
use App\Models\Simulation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-100805 — os quatro simuladores públicos de seguros são anónimos, sem
 * CSRF, e cada pedido chamava a Real Vida (que limita o IP do nosso servidor)
 * e punha uma lead no Centro de Leads. Só havia o throttle por IP. Agora:
 * honeypot (como o do crédito) e um teto global por hora, só dos públicos.
 */
class PublicInsuranceSimulatorCapTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    private const UNAVAILABLE = 'Simulador temporariamente indisponível, tente mais tarde ou peça contacto';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        RateLimiter::clear(SimulateController::PUBLIC_INSURER_CALLS_KEY);
        RateLimiter::clear(SimulateController::PUBLIC_INSURER_CALLS_IP_KEY.'203.0.113.10');
        RateLimiter::clear(SimulateController::PUBLIC_INSURER_CALLS_IP_KEY.'203.0.113.11');
        config([
            'services.real_vida.vp.username' => 'u',
            'services.real_vida.vp.password' => 'p',
        ]);
    }

    public static function publicRoutes(): array
    {
        return [
            'Vida Pleno' => ['simulate-vp-public'],
            'Vida Habitação' => ['simulate-vh-public'],
            'Saúde' => ['simulate-health-public'],
            'Acidentes Pessoais' => ['simulate-personal-accidents-public'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicRoutes')]
    public function test_a_filled_honeypot_never_reaches_the_insurer_nor_the_lead_centre(string $route): void
    {
        $this->fakeRealVida();

        $this->postJson(route($route), [
            'website' => 'http://spam.example',
            'email' => 'bot@example.com',
            'phone' => '910000000',
            'policyHolderAge' => 40,
        ])
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', null)
            ->assertJsonPath('simulation_id', null)
            // A resposta não nomeia o campo-armadilha.
            ->assertDontSee('website');

        $this->assertRealVidaNotCalled();
        $this->assertSame(0, Simulation::count());
        $this->assertSame(0, Lead::count());
        $this->assertSame(0, RateLimiter::attempts(SimulateController::PUBLIC_INSURER_CALLS_KEY));
    }

    public function test_an_array_honeypot_counts_as_filled(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['website' => ['x']]))
            ->assertStatus(200);

        $this->assertRealVidaNotCalled();
    }

    public function test_an_empty_honeypot_is_a_normal_simulation_and_is_counted(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['website' => '']))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(1, Simulation::count());
        $this->assertSame(1, RateLimiter::attempts(SimulateController::PUBLIC_INSURER_CALLS_KEY));
        $this->assertArrayNotHasKey('website', Simulation::firstOrFail()->form_data);
    }

    public function test_the_global_cap_refuses_without_calling_the_insurer_whatever_the_ip(): void
    {
        $this->fakeRealVida();
        for ($i = 0; $i < SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR; $i++) {
            RateLimiter::hit(SimulateController::PUBLIC_INSURER_CALLS_KEY, 3600);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.random_int(1, 254)])
            ->postJson(route('simulate-vp-public'), $this->vpPayload())
            ->assertStatus(503)
            ->assertJsonPath('error', self::UNAVAILABLE);

        $this->assertRealVidaNotCalled();
        $this->assertSame(0, Simulation::count());
    }

    public function test_a_validation_error_is_not_counted(): void
    {
        $this->fakeRealVida();

        $this->postJson(route('simulate-vp-public'), $this->vpPayload(['policyHolderNIF' => '123']))
            ->assertStatus(400);

        $this->assertSame(0, RateLimiter::attempts(SimulateController::PUBLIC_INSURER_CALLS_KEY));
    }

    public function test_internal_simulations_are_not_counted_nor_blocked_by_the_public_cap(): void
    {
        $this->fakeRealVida();
        for ($i = 0; $i < SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR; $i++) {
            RateLimiter::hit(SimulateController::PUBLIC_INSURER_CALLS_KEY, 3600);
        }
        $staff = User::factory()->create(['can_access_insurance' => true]);

        $this->actingAs($staff)->postJson(route('simulate-vp'), $this->vpPayload())
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(
            SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR,
            RateLimiter::attempts(SimulateController::PUBLIC_INSURER_CALLS_KEY)
        );
    }

    public function test_one_ip_cannot_spend_the_global_budget_it_has_its_own_hourly_budget(): void
    {
        // Revisões t40/t42 do #1127: a 20/min um só IP gastava os 120/h em
        // ~6 min e bloqueava toda a gente. Agora pára no seu orçamento.
        $this->fakeRealVida();
        $hot = ['REMOTE_ADDR' => '203.0.113.10'];

        for ($i = 0; $i < SimulateController::PUBLIC_INSURER_CALLS_PER_IP_PER_HOUR; $i++) {
            $this->withServerVariables($hot)->postJson(route('simulate-vp-public'), $this->vpPayload())->assertOk();
        }
        $calls = count(Http::recorded());

        $this->withServerVariables($hot)->postJson(route('simulate-vp-public'), $this->vpPayload())
            ->assertStatus(503)
            ->assertJsonPath('error', self::UNAVAILABLE);
        $this->assertSame($calls, count(Http::recorded()), 'O pedido acima do orçamento do IP não pode chamar a Real Vida.');

        // Os outros visitantes continuam a simular.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])
            ->postJson(route('simulate-vp-public'), $this->vpPayload())->assertOk();
        $this->assertLessThan(
            SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR,
            RateLimiter::attempts(SimulateController::PUBLIC_INSURER_CALLS_KEY)
        );
    }

    public function test_the_global_cap_trip_is_an_error_once_per_hour(): void
    {
        $this->fakeRealVida();
        for ($i = 0; $i < SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR; $i++) {
            RateLimiter::hit(SimulateController::PUBLIC_INSURER_CALLS_KEY, 3600);
        }
        Log::spy();

        foreach (['198.51.100.1', '198.51.100.2', '198.51.100.3'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson(route('simulate-vp-public'), $this->vpPayload())->assertStatus(503);
        }

        // Erro (chega ao GlitchTip), uma vez por hora — não um por pedido.
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => str_contains($message, 'teto global'))
            ->once();
    }

    public function test_a_request_refused_by_one_limit_does_not_consume_the_other(): void
    {
        $this->fakeRealVida();
        $ip = '203.0.113.10';
        $ipKey = SimulateController::PUBLIC_INSURER_CALLS_IP_KEY.$ip;

        // IP esgotado: o global não é consumido.
        for ($i = 0; $i < SimulateController::PUBLIC_INSURER_CALLS_PER_IP_PER_HOUR; $i++) {
            RateLimiter::hit($ipKey, 3600);
        }
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson(route('simulate-vp-public'), $this->vpPayload())->assertStatus(503);
        $this->assertSame(0, RateLimiter::attempts(SimulateController::PUBLIC_INSURER_CALLS_KEY));

        // Global esgotado: o IP não é consumido.
        RateLimiter::clear($ipKey);
        for ($i = 0; $i < SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR; $i++) {
            RateLimiter::hit(SimulateController::PUBLIC_INSURER_CALLS_KEY, 3600);
        }
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson(route('simulate-vp-public'), $this->vpPayload())->assertStatus(503);
        $this->assertSame(0, RateLimiter::attempts($ipKey));
        $this->assertRealVidaNotCalled();
    }

    public function test_the_last_slot_is_reserved_once_sequentially(): void
    {
        $this->fakeRealVida();
        for ($i = 0; $i < SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR - 1; $i++) {
            RateLimiter::hit(SimulateController::PUBLIC_INSURER_CALLS_KEY, 3600);
        }

        $this->postJson(route('simulate-vp-public'), $this->vpPayload())->assertOk();
        $this->postJson(route('simulate-vp-public'), $this->vpPayload())->assertStatus(503);
        $this->assertSame(
            SimulateController::PUBLIC_INSURER_CALLS_PER_HOUR,
            RateLimiter::attempts(SimulateController::PUBLIC_INSURER_CALLS_KEY)
        );
    }
}
