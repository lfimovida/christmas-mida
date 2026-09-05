<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A autenticação existe — vive em /iniciar-sessao e /sair (routes/auth.php:
 * login / logout). O scaffold do Breeze batia em /login e /logout, URLs que
 * esta aplicação nunca teve (regra da casa: nomes de rota em inglês, segmentos
 * de URL em português), pelo que três dos quatro casos morriam num 404 antes
 * de chegarem às asserções.
 *
 * Corrigidos os URLs; nenhuma asserção foi enfraquecida. (LF-100136)
 */
class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_can_be_rendered(): void
    {
        $response = $this->get('/iniciar-sessao');

        $response->assertStatus(200);
    }

    public function test_users_can_authenticate_using_the_login_screen(): void
    {
        $user = User::factory()->create();

        $response = $this->post('/iniciar-sessao', [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('homepage', absolute: false));
    }

    public function test_users_can_not_authenticate_with_invalid_password(): void
    {
        $user = User::factory()->create();

        $this->post('/iniciar-sessao', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_users_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post('/sair');

        $this->assertGuest();
        $response->assertRedirect('/');
    }
}
