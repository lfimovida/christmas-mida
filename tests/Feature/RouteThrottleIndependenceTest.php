<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * LF-100482 — um `throttle:N,M` sem nome usava a mesma chave (user id, ou IP em
 * visitantes) em todas as rotas, ou seja UM contador por utilizador: 11
 * heartbeats de vídeo e o primeiro `POST tickets` do minuto dava 429. Cada
 * família de rotas tem agora o seu limitador com nome, com o mesmo N/minuto de
 * antes; a única mudança é a independência entre rotas.
 */
class RouteThrottleIndependenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Notification::fake();
        config(['services.projectstasks.tickets_url' => null, 'services.projectstasks.tickets_secret' => null]);

        Role::findOrCreate('Consultant', 'web');
    }

    private function consultant(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        return $user->fresh();
    }

    private function beat(User $user)
    {
        // O throttle corre antes do controlador: um vídeo inexistente basta
        // para consumir o contador (a resposta é 4xx, nunca 429, enquanto houver quota).
        return $this->actingAs($user)->postJson(route('academy.trainee.modules.video-progress', 999999), ['position' => 1, 'duration' => 5]);
    }

    private function ticket(User $user)
    {
        return $this->actingAs($user)->post(route('tickets.store'), [
            'category' => 'problema_plataforma',
            'title' => 'O botão Guardar não responde',
            'description' => 'Carrego em Guardar no processo e nada acontece.',
        ]);
    }

    public function test_video_heartbeats_do_not_eat_the_ticket_quota(): void
    {
        $user = $this->consultant();

        for ($i = 0; $i < 11; $i++) {
            $this->assertNotSame(429, $this->beat($user)->getStatusCode(), "heartbeat $i");
        }

        $this->assertNotSame(429, $this->ticket($user)->getStatusCode(), 'o 1.º ticket do minuto não pode dar 429 por causa dos heartbeats');
    }

    public function test_a_limiter_still_blocks_at_its_own_n_plus_one_with_the_pt_message(): void
    {
        $user = $this->consultant();

        for ($i = 0; $i < 10; $i++) {
            $this->assertNotSame(429, $this->ticket($user)->getStatusCode(), "ticket $i");
        }

        $this->ticket($user)->assertStatus(429);

        // O de outra família continua livre.
        $this->assertNotSame(429, $this->beat($user)->getStatusCode());

        $this->actingAs($user)->post(route('tickets.store'), [], ['Accept' => 'text/html'])
            ->assertStatus(429)
            ->assertSee('Foram efetuados demasiados pedidos');
    }

    public function test_the_video_limiter_blocks_at_40_per_minute(): void
    {
        $user = $this->consultant();

        for ($i = 0; $i < 40; $i++) {
            $this->assertNotSame(429, $this->beat($user)->getStatusCode(), "heartbeat $i");
        }

        $this->beat($user)->assertStatus(429);
    }

    public function test_limits_are_per_user_not_global(): void
    {
        $a = $this->consultant();
        $b = $this->consultant();

        for ($i = 0; $i < 10; $i++) {
            $this->ticket($a);
        }
        $this->ticket($a)->assertStatus(429);

        $this->assertNotSame(429, $this->ticket($b)->getStatusCode());
    }

    public function test_guest_routes_are_keyed_by_ip_and_independent_per_route(): void
    {
        Route::middleware('web')->post('/__t/a', fn () => 'ok')->middleware('throttle:tickets-store');
        Route::middleware('web')->post('/__t/b', fn () => 'ok')->middleware('throttle:tickets-comment');

        for ($i = 0; $i < 10; $i++) {
            $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
                ->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])->post('/__t/a')->assertOk();
        }

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])->post('/__t/a')->assertStatus(429);
        // Outro limitador, mesmo IP: livre.
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])->post('/__t/b')->assertOk();
        // Outro IP: livre.
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class)
            ->withServerVariables(['REMOTE_ADDR' => '10.2.2.2'])->post('/__t/a')->assertOk();
    }

    public function test_no_bare_numeric_throttle_is_left_on_authenticated_routes(): void
    {
        $bare = [];
        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $mw) {
                if (is_string($mw) && preg_match('/^throttle:\d+(,\d+)?$/', $mw)) {
                    $bare[] = $route->methods()[0].' '.$route->uri().' '.$mw;
                }
            }
        }

        $this->assertSame([], $bare, 'Use um RateLimiter::for() com nome (LF-100482), nunca throttle:N,M sem nome.');
    }
}
