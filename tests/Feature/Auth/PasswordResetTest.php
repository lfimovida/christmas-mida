<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\CustomResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * A recuperação de password vive em /recuperar-password e /redefinir-password
 * (routes/auth.php: password.request / password.email / password.reset /
 * password.store). O scaffold batia em /forgot-password e /reset-password —
 * 404 nos quatro casos.
 *
 * A notificação também não é a do Laravel: App\Models\User sobrepõe
 * sendPasswordResetNotification() para enviar a
 * App\Notifications\CustomResetPasswordNotification (assunto em pt-PT e
 * template próprio). O scaffold esperava a Illuminate\Auth\Notifications\
 * ResetPassword, que esta aplicação nunca envia. A asserção passa a nomear a
 * classe real — assim o envio de recuperação de password fica coberto e uma
 * regressão para a notificação genérica seria apanhada.
 *
 * Corrigidos os URLs e a classe da notificação; nenhuma asserção foi
 * enfraquecida. (LF-100136)
 */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_link_screen_can_be_rendered(): void
    {
        $response = $this->get('/recuperar-password');

        $response->assertStatus(200);
    }

    public function test_reset_password_link_can_be_requested(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/recuperar-password', ['email' => $user->email]);

        Notification::assertSentTo($user, CustomResetPasswordNotification::class);
    }

    public function test_reset_password_screen_can_be_rendered(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/recuperar-password', ['email' => $user->email]);

        Notification::assertSentTo($user, CustomResetPasswordNotification::class, function ($notification) {
            $response = $this->get('/redefinir-password/'.$notification->token);

            $response->assertStatus(200);

            return true;
        });
    }

    public function test_password_can_be_reset_with_valid_token(): void
    {
        Notification::fake();

        $user = User::factory()->create();

        $this->post('/recuperar-password', ['email' => $user->email]);

        Notification::assertSentTo($user, CustomResetPasswordNotification::class, function ($notification) use ($user) {
            $response = $this->post('/redefinir-password', [
                'token' => $notification->token,
                'email' => $user->email,
                'password' => 'password',
                'password_confirmation' => 'password',
            ]);

            $response
                ->assertSessionHasNoErrors()
                ->assertRedirect(route('login'));

            return true;
        });
    }
}
