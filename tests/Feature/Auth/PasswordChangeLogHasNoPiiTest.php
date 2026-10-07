<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * LF-100351 — o log de uma mudança de password leva ids e tipos, nunca o
 * email, o IP nem o user agent do utilizador.
 */
class PasswordChangeLogHasNoPiiTest extends TestCase
{
    use RefreshDatabase;

    private const UA = 'LF100351-UA/9.9 (marcador)';

    private const NEW = 'Nova#2026-lfZ9x';

    private array $lines = [];

    private function capture(): void
    {
        $this->lines = [];
        $spy = Log::partialMock();
        foreach (['info', 'warning', 'error'] as $level) {
            $spy->shouldReceive($level)->andReturnUsing(function ($message, $context = []) {
                $this->lines[] = [(string) $message, (array) $context];
            });
        }
    }

    private function assertNoPii(User $user): void
    {
        $this->assertNotEmpty($this->lines, 'a mudança de password deixou de ser registada');
        foreach ($this->lines as [$message, $context]) {
            $blob = $message.json_encode($context);
            $this->assertStringNotContainsString($user->email, $blob);
            $this->assertStringNotContainsString('127.0.0.1', $blob);
            $this->assertStringNotContainsString(self::UA, $blob);
            foreach (['user_email', 'email', 'ip', 'request_ip', 'user_agent', 'request_url'] as $key) {
                $this->assertArrayNotHasKey($key, $context);
            }
        }
        $this->assertTrue(
            collect($this->lines)->contains(fn ($l) => ($l[1]['user_id'] ?? null) === $user->id),
            'o user_id tem de continuar no log'
        );
    }

    public function test_password_update_regista_sem_email_ip_nem_user_agent(): void
    {
        $user = User::factory()->create(['password' => 'Antiga#2026-lfA1']);
        $this->capture();

        $this->actingAs($user)->withHeader('User-Agent', self::UA)
            ->put(route('password.update'), [
                'current_password' => 'Antiga#2026-lfA1',
                'password' => self::NEW,
                'password_confirmation' => self::NEW,
            ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check(self::NEW, $user->fresh()->password));
        $this->assertNoPii($user);
    }

    public function test_password_reset_regista_sem_email_ip_nem_user_agent(): void
    {
        $user = User::factory()->create(['password' => 'Antiga#2026-lfA1']);
        $token = Password::broker()->createToken($user);
        $this->capture();

        $this->withHeader('User-Agent', self::UA)
            ->post(route('password.store'), [
                'token' => $token,
                'email' => $user->email,
                'password' => self::NEW,
                'password_confirmation' => self::NEW,
            ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check(self::NEW, $user->fresh()->password));
        $this->assertNoPii($user);
    }

    public function test_hook_do_user_bloqueia_password_em_texto_simples_fora_das_rotas(): void
    {
        $user = User::factory()->create(['password' => 'Antiga#2026-lfA1']);
        $before = $user->fresh()->password;
        $this->capture();

        // Texto simples: a cast faz o hash e só o hook saving o trava.
        $user->password = self::NEW;
        $user->save();

        $this->assertSame($before, $user->fresh()->password);
        $this->assertNotEmpty(
            array_filter($this->lines, fn ($l) => str_contains($l[0], 'CRITICAL')),
            'o hook saving tem de registar o bloqueio'
        );
        $this->assertNoPii($user);
    }

    public function test_hook_do_user_bloqueia_setrawattributes_fora_das_rotas(): void
    {
        $user = User::factory()->create(['password' => 'Antiga#2026-lfA1']);
        $before = $user->fresh()->password;
        $this->capture();

        $user->setRawAttributes(array_merge($user->getAttributes(), ['password' => Hash::make(self::NEW)]));
        $user->save();

        $this->assertSame($before, $user->fresh()->password);
        $this->assertNotEmpty(array_filter($this->lines, fn ($l) => str_contains($l[0], 'CRITICAL')));
        $this->assertNoPii($user);
    }

    public function test_falha_do_mailer_nao_regista_o_endereco(): void
    {
        $user = User::factory()->create();
        $this->app->instance(
            \Illuminate\Contracts\Notifications\Dispatcher::class,
            \Mockery::mock(\Illuminate\Contracts\Notifications\Dispatcher::class)
                ->shouldReceive('send')
                ->andThrow(new \RuntimeException('Connection refused for <'.$user->email.'>'))
                ->getMock()
        );
        $this->capture();

        $this->assertFalse(\App\Services\UserPasswordService::sendSetPasswordEmail($user));

        $this->assertNotEmpty($this->lines);
        foreach ($this->lines as [$message, $context]) {
            $this->assertStringNotContainsString($user->email, $message.json_encode($context));
            $this->assertArrayNotHasKey('email', $context);
        }
    }

    public function test_guarda_continua_a_bloquear_escrita_fora_das_rotas_de_password(): void
    {
        $user = User::factory()->create(['password' => 'Antiga#2026-lfA1']);
        $before = $user->fresh()->password;
        $this->capture();

        $user->password = Hash::make(self::NEW);
        $user->save();

        $this->assertSame($before, $user->fresh()->password);
        $this->assertNoPii($user);
    }
}
