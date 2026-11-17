<?php

namespace Tests\Feature\Auth;

use App\Models\EmailNotificationSetting;
use App\Models\User;
use App\Notifications\CustomResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * LF-100683 — POST /recuperar-password (pedir o link de reposição) tem limite
 * por IP: 6 por minuto, como o `password-reset-submit` do LF-100648. O
 * Laravel só trava a mesma conta (1/min); sem isto, uma só máquina podia
 * disparar pedidos para muitos emails diferentes e pôr carga no servidor de
 * email.
 *
 * Ao 7.º pedido a pessoa vê a mensagem no próprio formulário (não uma página
 * 429), igual exista a conta ou não. O email de reposição continua sempre
 * ligado: não passa pelas Definições de Email.
 */
class PasswordResetRequestThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const LIMITED = 'Demasiados pedidos. Tente novamente daqui a um minuto.';

    protected function setUp(): void
    {
        parent::setUp();

        // Como em produção: com APP_DEBUG=true o handler de bootstrap/app.php
        // deixa o Laravel responder e o 500 do limite não se via.
        config(['app.debug' => false]);
    }

    private function request(string $email, string $ip = '127.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->from('/recuperar-password')
            ->post('/recuperar-password', ['email' => $email]);
    }

    /** Status, destino e sessão: o que distinguiria uma resposta da outra. */
    private function shape($response): array
    {
        return [
            'status' => $response->getStatusCode(),
            'location' => $response->headers->get('Location'),
            'status_flash' => session('status'),
            'errors' => session('errors')?->getBag('default')->toArray() ?? [],
        ];
    }

    public function test_the_seventh_request_from_one_ip_gets_the_limit_message_on_the_form(): void
    {
        Notification::fake();
        $users = User::factory()->count(3)->create();

        $shapes = [];
        for ($i = 0; $i < 6; $i++) {
            // Alterna entre contas que existem e emails sem conta.
            $email = $i % 2 === 0 ? $users[intdiv($i, 2)]->email : "ninguem-{$i}-683@invalid.example";
            $response = $this->request($email);
            $response->assertRedirect('/recuperar-password')
                ->assertSessionHas('status', __('passwords.sent'))
                ->assertSessionHasNoErrors();
            $shapes[] = $this->shape($response);
            $this->flushSession();
        }
        // Até ao limite, existir ou não a conta dá a mesma resposta.
        $this->assertCount(1, array_unique(array_map('serialize', $shapes)));

        // O 7.º: a mensagem neutra no formulário, não uma página 429, e a
        // mesma quer o email tenha conta quer não.
        $known = $this->request($users[0]->email);
        $known->assertRedirect('/recuperar-password')
            ->assertSessionHasErrors(['email' => self::LIMITED])
            ->assertSessionMissing('status');
        $knownShape = $this->shape($known);
        $this->flushSession();

        $unknown = $this->request('ninguem-7-683@invalid.example');
        $unknown->assertRedirect('/recuperar-password')
            ->assertSessionHasErrors(['email' => self::LIMITED]);
        $this->assertSame($knownShape, $this->shape($unknown));

        // O pedido travado não manda email a ninguém.
        foreach ($users as $user) {
            Notification::assertSentToTimes($user, CustomResetPasswordNotification::class, 1);
        }
    }

    public function test_another_ip_has_its_own_bucket(): void
    {
        Notification::fake();

        for ($i = 0; $i < 7; $i++) {
            $this->request("ninguem-{$i}-683@invalid.example");
        }
        $this->request('ninguem-x-683@invalid.example')->assertRedirect('/recuperar-password')->assertSessionHasErrors(['email' => self::LIMITED]);
        $this->flushSession();

        $user = User::factory()->create();
        $this->request($user->email, '203.0.113.9')
            ->assertRedirect('/recuperar-password')
            ->assertSessionHas('status', __('passwords.sent'))
            ->assertSessionHasNoErrors();
        Notification::assertSentTo($user, CustomResetPasswordNotification::class);
    }

    public function test_the_request_limit_does_not_spend_the_reset_submit_limit(): void
    {
        Notification::fake();

        for ($i = 0; $i < 7; $i++) {
            $this->request("ninguem-{$i}-683@invalid.example");
        }
        $this->request('ninguem-x-683@invalid.example')->assertRedirect('/recuperar-password')->assertSessionHasErrors(['email' => self::LIMITED]);
        $this->flushSession();

        // /redefinir-password tem o seu próprio balde de 6, inteiro.
        $payload = ['token' => 'x', 'email' => 'ninguem-3d2@invalid.example', 'password' => 'new-password', 'password_confirmation' => 'new-password'];
        for ($i = 0; $i < 6; $i++) {
            $this->from('/redefinir-password/x')->post('/redefinir-password', $payload)->assertRedirect('/redefinir-password/x');
        }
        $this->from('/redefinir-password/x')->post('/redefinir-password', $payload)->assertStatus(429);
    }

    public function test_the_reset_submit_limit_does_not_spend_the_request_limit(): void
    {
        Notification::fake();

        $payload = ['token' => 'x', 'email' => 'ninguem-3d2@invalid.example', 'password' => 'new-password', 'password_confirmation' => 'new-password'];
        for ($i = 0; $i < 7; $i++) {
            $this->from('/redefinir-password/x')->post('/redefinir-password', $payload);
        }

        $user = User::factory()->create();
        $this->request($user->email)
            ->assertSessionHas('status', __('passwords.sent'))
            ->assertSessionHasNoErrors();
        Notification::assertSentTo($user, CustomResetPasswordNotification::class);
    }

    public function test_the_reset_email_is_sent_with_every_email_setting_off(): void
    {
        Notification::fake();
        $this->assertGreaterThan(0, EmailNotificationSetting::count());
        EmailNotificationSetting::query()->update(['is_enabled' => false]);
        $this->assertSame(0, EmailNotificationSetting::where('is_enabled', true)->count());

        $user = User::factory()->create();
        $this->request($user->email)->assertSessionHas('status', __('passwords.sent'));

        Notification::assertSentTo($user, CustomResetPasswordNotification::class);
    }
}
