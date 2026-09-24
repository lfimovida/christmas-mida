<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Support\PasswordRehashAuthorization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * LF-100334 — o login refaz o hash da password quando o custo do bcrypt
 * configurado difere do guardado (em dev: 396 de 407 hashes com custo 10,
 * BCRYPT_ROUNDS=12). A guarda de password do User recusava essa escrita e
 * cada login registava «PasswordCast: Blocked attempt to replace hash with
 * different hash». O rehash passa agora por uma licença de uso único,
 * concedida pelo provider de autenticação depois de verificar a password em
 * claro contra o hash antigo; a guarda continua a travar tudo o resto.
 *
 * Nos testes BCRYPT_ROUNDS=4 (phpunit.xml): um hash de custo 10 é o «antigo».
 */
class PasswordRehashOnLoginTest extends TestCase
{
    use RefreshDatabase;

    private const PLAIN = 'Rehash#2026-lfX';

    private function userWithHash(string $hash): User
    {
        $user = User::factory()->create();
        // Escrita directa: é o estado que o dump de produção traz.
        DB::table('users')->where('id', $user->id)->update(['password' => $hash]);

        return $user->fresh();
    }

    private function cost(string $hash): int
    {
        return (int) password_get_info($hash)['options']['cost'];
    }

    public function test_login_com_hash_de_custo_antigo_actualiza_o_hash_sem_aviso(): void
    {
        $old = password_hash(self::PLAIN, PASSWORD_BCRYPT, ['cost' => 10]);
        $user = $this->userWithHash($old);

        // Âncora: o cenário pede mesmo rehash (custo guardado ≠ configurado).
        $this->assertSame(10, $this->cost($old));
        $this->assertSame(4, (int) config('hashing.bcrypt.rounds'));
        $this->assertTrue(Hash::needsRehash($old));

        Log::spy();

        $this->post('/iniciar-sessao', ['email' => $user->email, 'password' => self::PLAIN]);
        $this->assertAuthenticatedAs($user);

        $stored = DB::table('users')->where('id', $user->id)->value('password');

        // O hash foi actualizado para o custo actual e abre a MESMA password.
        $this->assertNotSame($old, $stored);
        $this->assertSame(4, $this->cost($stored));
        $this->assertTrue(Hash::check(self::PLAIN, $stored));

        // Ficou registado como rehash (info), não como bloqueio nem alteração.
        Log::shouldHaveReceived('info')
            ->withArgs(fn ($message) => str_starts_with($message, 'Password rehash on login allowed'))
            ->once();
        Log::shouldNotHaveReceived('error', [\Mockery::on(fn ($m) => str_contains($m, 'PasswordCast') || str_contains($m, 'rehashing blocked')), \Mockery::any()]);
        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($m) => str_contains($m, 'PASSWORD CHANGE') || str_contains($m, 'rehashing blocked')), \Mockery::any()]);
    }

    public function test_segundo_login_ja_nao_refaz_o_hash(): void
    {
        $old = password_hash(self::PLAIN, PASSWORD_BCRYPT, ['cost' => 10]);
        $user = $this->userWithHash($old);

        $this->post('/iniciar-sessao', ['email' => $user->email, 'password' => self::PLAIN]);
        $afterFirst = DB::table('users')->where('id', $user->id)->value('password');
        // Âncora: o primeiro login actualizou.
        $this->assertSame(4, $this->cost($afterFirst));

        $this->post('/sair');
        $this->post('/iniciar-sessao', ['email' => $user->email, 'password' => self::PLAIN]);
        $this->assertAuthenticatedAs($user);

        $this->assertSame($afterFirst, DB::table('users')->where('id', $user->id)->value('password'));
    }

    public function test_escrita_de_hash_fora_dos_caminhos_permitidos_continua_bloqueada(): void
    {
        $original = Hash::make(self::PLAIN);
        $user = $this->userWithHash($original);
        $intruder = Hash::make('outra-password-qualquer');

        Log::spy();

        $user->forceFill(['password' => $intruder])->save();

        // Âncora positiva: a guarda disparou e registou o bloqueio.
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => $message === 'PasswordCast: Blocked attempt to replace hash with different hash')
            ->once();

        $stored = DB::table('users')->where('id', $user->id)->value('password');
        $this->assertSame($original, $stored);
        $this->assertTrue(Hash::check(self::PLAIN, $stored));
        $this->assertFalse(Hash::check('outra-password-qualquer', $stored));
    }

    public function test_a_licenca_so_vale_para_o_hash_e_o_utilizador_autorizados(): void
    {
        $original = Hash::make(self::PLAIN);
        $user = $this->userWithHash($original);
        $other = $this->userWithHash($otherOriginal = Hash::make(self::PLAIN));

        $granted = Hash::make(self::PLAIN);
        $different = Hash::make('outra-password-qualquer');

        // Âncora: com a licença, o hash autorizado entra.
        PasswordRehashAuthorization::run($user, $granted, fn () => $user->forceFill(['password' => $granted])->save());
        $this->assertSame($granted, DB::table('users')->where('id', $user->id)->value('password'));

        // Outro hash dentro da licença: bloqueado.
        PasswordRehashAuthorization::run($user, $granted, fn () => $user->forceFill(['password' => $different])->save());
        $this->assertSame($granted, DB::table('users')->where('id', $user->id)->value('password'));

        // Outro utilizador com o hash autorizado: bloqueado.
        PasswordRehashAuthorization::run($user, $granted, fn () => $other->forceFill(['password' => $granted])->save());
        $this->assertSame($otherOriginal, DB::table('users')->where('id', $other->id)->value('password'));

        // Fora da licença, um hash diferente volta a ser bloqueado.
        $user->refresh();
        $user->forceFill(['password' => $different])->save();
        $this->assertSame($granted, DB::table('users')->where('id', $user->id)->value('password'));
    }
}
