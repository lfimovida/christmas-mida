<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100657 (auditoria #14) — o grupo api aceitava um id de sessão em claro.
 *
 * O EnsureApiSession corria antes do EncryptCookies e usava o valor cru do
 * cookie como id de sessão. Quem tivesse lido um id na tabela `sessions` (uma
 * cópia da BD, por exemplo) entrava nas rotas auth:web do grupo api sem a
 * APP_KEY e sem CSRF. O middleware saiu; o browser continua a entrar pelo
 * Sanctum stateful (Referer/Origin do APP_URL, cookie encriptado).
 */
class ApiRawSessionIdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['session.driver' => 'database']);
        Role::findOrCreate('Consultant', 'web');
    }

    /** Uma sessão autenticada gravada em `sessions`; devolve o id. */
    private function storedSessionFor(User $user): string
    {
        $store = app('session')->driver();
        $store->setId($id = Str::random(40));
        $store->put('login_web_'.sha1(SessionGuard::class), $user->id);
        $store->save();

        // O pedido seguinte só vê o utilizador se ler a sessão da tabela.
        app('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
        $this->assertSame(1, DB::table('sessions')->where('id', $id)->count());

        return $id;
    }

    private function consultant(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        return $user;
    }

    public function test_a_raw_session_id_in_the_cookie_does_not_authenticate_the_api(): void
    {
        $id = $this->storedSessionFor($this->consultant());

        // Sem Referer nem Origin: o Sanctum não trata o pedido como frontend.
        $this->withCredentials()->withUnencryptedCookie(config('session.cookie'), $id)
            ->getJson('/api/commission-policies')
            ->assertUnauthorized();
    }

    public function test_a_raw_session_id_cannot_reach_a_role_gated_api_post(): void
    {
        $user = $this->consultant();
        Role::findOrCreate('CEO', 'web');
        $user->assignRole('CEO');
        $id = $this->storedSessionFor($user);

        $this->withCredentials()->withUnencryptedCookie(config('session.cookie'), $id)
            ->postJson('/api/wallet/unlock', [])
            ->assertUnauthorized();
    }

    public function test_the_browser_still_reads_the_api_through_the_encrypted_cookie_from_the_app_origin(): void
    {
        // Âncora: o caminho legítimo (o frontend, e a app móvel que é uma
        // WebView da mesma origem) continua a funcionar.
        $id = $this->storedSessionFor($this->consultant());

        $this->withCredentials()->withCookie(config('session.cookie'), $id) // encriptado, como no browser
            ->withHeader('Referer', rtrim(config('app.url'), '/').'/comissoes')
            ->getJson('/api/commission-policies')
            ->assertOk();
    }

    public function test_the_encrypted_cookie_without_a_frontend_origin_is_not_a_session_either(): void
    {
        $id = $this->storedSessionFor($this->consultant());

        $this->withCredentials()->withCookie(config('session.cookie'), $id)
            ->getJson('/api/commission-policies')
            ->assertUnauthorized();
    }
}
