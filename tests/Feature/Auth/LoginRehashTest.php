<?php

namespace Tests\Feature\Auth;

use App\Auth\RehashingUserProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Timebox;
use Tests\TestCase;

/**
 * LF-100486 — o login sobe o custo do bcrypt (App\Auth\RehashingUserProvider)
 * sem passar pela guarda das passwords, que continua a bloquear o resto.
 *
 * Em dev (dump de prod, 25/10/2026) 396 de 414 hashes têm custo 10 com
 * BCRYPT_ROUNDS=12. Nos testes BCRYPT_ROUNDS=4 (phpunit.xml); aqui o alvo
 * passa a 6, para haver um custo abaixo (4), igual (6) e acima (7).
 */
class LoginRehashTest extends TestCase
{
    use RefreshDatabase;

    private const PLAIN = 'Rehash#2026-lfX';

    private const TARGET = 6;

    private const BLOCKED = 'PasswordCast: Blocked attempt to replace hash with different hash';

    protected function setUp(): void
    {
        parent::setUp();
        config(['hashing.bcrypt.rounds' => self::TARGET]);
    }

    private function userWithHash(string $hash): User
    {
        $user = User::factory()->create();
        // Escrita directa: é o estado que o dump de produção traz.
        DB::table('users')->where('id', $user->id)->update(['password' => $hash]);

        return $user->fresh();
    }

    private function storedHash(User $user): string
    {
        return DB::table('users')->where('id', $user->id)->value('password');
    }

    private function bcrypt(int $cost, string $plain = self::PLAIN): string
    {
        return password_hash($plain, PASSWORD_BCRYPT, ['cost' => $cost]);
    }

    /** Nenhuma linha de log leva um hash (nem o velho, nem o novo). */
    private function assertNoHashInLogs(): void
    {
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $level) {
            Log::shouldNotHaveReceived($level, [\Mockery::any(), \Mockery::on(
                fn ($context) => str_contains(json_encode($context), '$2y$')
            )]);
        }
    }

    public function test_login_com_custo_abaixo_do_configurado_reescreve_o_hash_sem_a_guarda(): void
    {
        $old = $this->bcrypt(4);
        $user = $this->userWithHash($old);
        $updatedAt = DB::table('users')->where('id', $user->id)->value('updated_at');

        Log::spy();

        $this->post('/iniciar-sessao', ['email' => $user->email, 'password' => self::PLAIN]);

        $this->assertAuthenticatedAs($user);

        $new = $this->storedHash($user);
        $this->assertNotSame($old, $new);
        $this->assertSame(self::TARGET, password_get_info($new)['options']['cost']);
        $this->assertTrue(Hash::check(self::PLAIN, $new));
        // O modelo da sessão tem o hash gravado (o remember_token e o
        // AuthenticateSession leem este).
        $this->assertSame($new, Auth::user()->getAuthPassword());
        $this->assertFalse(Auth::user()->isDirty('password'));
        // UPDATE direto: não mexe no updated_at da ficha.
        $this->assertSame($updatedAt, DB::table('users')->where('id', $user->id)->value('updated_at'));

        Log::shouldHaveReceived('info')
            ->withArgs(fn ($m, $c = []) => $m === 'LF-100486: custo do bcrypt subido no login'
                && $c === ['user_id' => $user->id, 'from_cost' => 4, 'to_cost' => self::TARGET])
            ->once();
        Log::shouldNotHaveReceived('error', [self::BLOCKED, \Mockery::any()]);
        Log::shouldNotHaveReceived('error', [\Mockery::on(fn ($m) => is_string($m) && str_contains($m, 'rehashing blocked')), \Mockery::any()]);
        $this->assertNoHashInLogs();

        // E o login seguinte entra com o hash novo.
        $this->post('/sair');
        $this->post('/iniciar-sessao', ['email' => $user->email, 'password' => self::PLAIN]);
        $this->assertAuthenticatedAs($user);
        $this->assertSame($new, $this->storedHash($user));
    }

    public function test_login_com_lembrar_me_grava_o_remember_token_sem_tocar_na_guarda(): void
    {
        $user = $this->userWithHash($this->bcrypt(4));

        Log::spy();

        $this->post('/iniciar-sessao', ['email' => $user->email, 'password' => self::PLAIN, 'remember' => 'on']);

        $this->assertAuthenticatedAs($user);
        $row = DB::table('users')->where('id', $user->id)->first(['password', 'remember_token']);
        $this->assertSame(self::TARGET, password_get_info($row->password)['options']['cost']);
        $this->assertNotEmpty($row->remember_token);
        Log::shouldNotHaveReceived('error', [self::BLOCKED, \Mockery::any()]);
        Log::shouldNotHaveReceived('error', [\Mockery::on(fn ($m) => is_string($m) && str_contains($m, 'rehashing blocked')), \Mockery::any()]);
    }

    public function test_custo_igual_ou_acima_do_configurado_fica_como_esta(): void
    {
        foreach ([self::TARGET, self::TARGET + 1] as $cost) {
            $hash = $this->bcrypt($cost);
            $user = $this->userWithHash($hash);

            $this->post('/iniciar-sessao', ['email' => $user->email, 'password' => self::PLAIN]);
            $this->assertAuthenticatedAs($user);

            $this->assertSame($hash, $this->storedHash($user), "custo {$cost}");
            $this->post('/sair');
        }
    }

    public function test_password_errada_nao_escreve_nada(): void
    {
        $old = $this->bcrypt(4);
        $user = $this->userWithHash($old);

        $this->post('/iniciar-sessao', ['email' => $user->email, 'password' => 'errada-'.self::PLAIN]);

        $this->assertGuest();
        $this->assertSame($old, $this->storedHash($user));
    }

    public function test_hash_alterado_entretanto_nao_e_pisado(): void
    {
        $old = $this->bcrypt(4);
        $user = $this->userWithHash($old);
        // Uma reposição grava outra password entre a verificação e a escrita.
        $reset = $this->bcrypt(self::TARGET, 'reposta-'.self::PLAIN);
        DB::table('users')->where('id', $user->id)->update(['password' => $reset]);

        Auth::guard('web')->getProvider()->rehashPasswordIfRequired($user, ['password' => self::PLAIN]);

        $this->assertSame($reset, $this->storedHash($user));
        $this->assertSame($old, $user->getAuthPassword());
    }

    public function test_so_sobe_bcrypt_e_nunca_desce(): void
    {
        $this->assertSame(10, RehashingUserProvider::weakerBcryptCost($this->bcrypt(10), 12));
        $this->assertNull(RehashingUserProvider::weakerBcryptCost($this->bcrypt(12), 12));
        $this->assertNull(RehashingUserProvider::weakerBcryptCost($this->bcrypt(12), 10));
        $this->assertNull(RehashingUserProvider::weakerBcryptCost(password_hash('x', PASSWORD_ARGON2ID), 12));
        $this->assertNull(RehashingUserProvider::weakerBcryptCost('', 12));
        $this->assertNull(RehashingUserProvider::weakerBcryptCost(null, 12));
        $this->assertNull(RehashingUserProvider::weakerBcryptCost('texto-simples-com-sessenta-caracteres-0123456789abcdefghijkl', 12));
    }

    public function test_o_guard_web_usa_o_provider_com_rehash_ligado(): void
    {
        // Âncora: sem isto, desligar o rehash_on_login ou voltar ao driver
        // `eloquent` deixava o login sem rehash e o primeiro teste a explicar
        // a falha de forma indireta.
        $this->assertTrue(config('hashing.rehash_on_login'));
        $this->assertInstanceOf(RehashingUserProvider::class, Auth::guard('web')->getProvider());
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

        $stored = $this->storedHash($user);
        $this->assertSame($original, $stored);
        $this->assertTrue(Hash::check(self::PLAIN, $stored));
        $this->assertFalse(Hash::check('outra-password-qualquer', $stored));
    }

    public function test_o_caminho_force_do_laravel_continua_sujeito_a_guarda(): void
    {
        // logoutOtherDevices() chama o provider com force: true. Fora das
        // rotas de password isso continua a ser recusado pela guarda — o
        // provider não abre um atalho para escrever a password.
        $original = $this->bcrypt(4);
        $user = $this->userWithHash($original);

        Auth::guard('web')->getProvider()->rehashPasswordIfRequired($user, ['password' => self::PLAIN], true);

        $this->assertSame($original, $this->storedHash($user));
    }

    public function test_login_falhado_com_email_existente_ou_inexistente_usa_o_mesmo_timebox(): void
    {
        // Com custo 12 a verificação leva ~190 ms: os 200 ms do Laravel não
        // escondiam a diferença entre «email existe» e «não existe».
        $this->assertSame(500000, config('auth.timebox_duration'));

        $timebox = new class extends Timebox
        {
            public array $calls = [];

            public function call(callable $callback, int $microseconds)
            {
                $this->calls[] = $microseconds;

                return $callback($this);
            }
        };

        $guard = Auth::guard('web');
        (fn () => $this->timebox = $timebox)->call($guard);

        $known = $this->userWithHash($this->bcrypt(12));

        $this->post('/iniciar-sessao', ['email' => $known->email, 'password' => 'errada-'.self::PLAIN]);
        $this->assertGuest();
        $this->post('/iniciar-sessao', ['email' => 'ninguem-'.$known->id.'@invalid.example', 'password' => 'errada-'.self::PLAIN]);
        $this->assertGuest();

        // Âncora: o guard do pedido é o mesmo onde o timebox foi trocado.
        $this->assertSame($guard, Auth::guard('web'));
        $this->assertSame([500000, 500000], $timebox->calls);
    }
}
