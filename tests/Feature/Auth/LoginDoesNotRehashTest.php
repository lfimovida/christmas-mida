<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * LF-100334 — o login não reescreve a password (config/hashing.php:
 * rehash_on_login = false). Em dev, 396 de 407 hashes têm custo 10 com
 * BCRYPT_ROUNDS=12: com o rehash ligado, cada login desses utilizadores
 * tentava gravar um hash novo, a guarda PasswordCast recusava e registava
 * «PasswordCast: Blocked attempt to replace hash with different hash».
 *
 * Nos testes BCRYPT_ROUNDS=4 (phpunit.xml): um hash de custo 10 é o «antigo».
 */
class LoginDoesNotRehashTest extends TestCase
{
    use RefreshDatabase;

    private const PLAIN = 'Rehash#2026-lfX';

    private const BLOCKED = 'PasswordCast: Blocked attempt to replace hash with different hash';

    private function userWithHash(string $hash): User
    {
        $user = User::factory()->create();
        // Escrita directa: é o estado que o dump de produção traz.
        DB::table('users')->where('id', $user->id)->update(['password' => $hash]);

        return $user->fresh();
    }

    public function test_login_com_hash_de_custo_antigo_nao_escreve_a_password_nem_avisa(): void
    {
        $old = password_hash(self::PLAIN, PASSWORD_BCRYPT, ['cost' => 10]);
        $user = $this->userWithHash($old);

        // Âncora: o cenário é o que o Laravel refaria (custo guardado ≠ configurado).
        // Sem needsRehash o teste não tem sujeito: com BCRYPT_ROUNDS=10 e
        // rehash_on_login=true continuava verde (mutação na revisão do PR #397).
        $this->assertSame(10, password_get_info($old)['options']['cost']);
        $this->assertTrue(Hash::needsRehash($old));

        Log::spy();

        $this->post('/iniciar-sessao', ['email' => $user->email, 'password' => self::PLAIN]);

        // Âncora: o login funcionou com o hash antigo.
        $this->assertAuthenticatedAs($user);

        $this->assertSame($old, DB::table('users')->where('id', $user->id)->value('password'));
        Log::shouldNotHaveReceived('error', [self::BLOCKED, \Mockery::any()]);
        Log::shouldNotHaveReceived('error', [\Mockery::on(fn ($m) => is_string($m) && str_contains($m, 'rehashing blocked')), \Mockery::any()]);
    }

    public function test_escrita_de_hash_fora_dos_caminhos_permitidos_continua_bloqueada(): void
    {
        $original = Hash::make(self::PLAIN);
        $user = $this->userWithHash($original);

        Log::spy();

        $user->forceFill(['password' => Hash::make('outra-password-qualquer')])->save();

        // Âncora positiva: a guarda disparou e registou o bloqueio.
        // O hash intacto é defendido por duas camadas: PasswordCast::set e o
        // hook saving de User. Desarmar só uma deixa este teste verde; desarmar
        // as duas põe-no vermelho na asserção do hash (revisão do PR #397).
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message) => $message === self::BLOCKED)
            ->once();

        $stored = DB::table('users')->where('id', $user->id)->value('password');
        $this->assertSame($original, $stored);
        $this->assertTrue(Hash::check(self::PLAIN, $stored));
        $this->assertFalse(Hash::check('outra-password-qualquer', $stored));
    }
}
