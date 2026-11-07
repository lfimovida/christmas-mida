<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\CustomResetPasswordNotification;
use App\Notifications\SetPasswordNotification;
use App\Support\ReleaseClientEarly;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * LF-100648 — endurecer o login (auditoria run 2, leads #26, #27, #56):
 *  - mudar a password termina as OUTRAS sessões e roda o remember_token
 *    (a sessão atual continua); repor a password termina todas;
 *  - os links de reposição/definição de password usam o APP_URL, nunca o
 *    host do pedido;
 *  - a submissão da reposição não revela se o email tem conta.
 */
class PasswordSessionHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // O phpunit.xml usa o driver `array`; a revogação por utilizador só
        // existe com o driver `database` (o de dev e de produção).
        config(['session.driver' => 'database']);
    }

    private function seedSession(string $id, User $user): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => base64_encode(serialize([])),
            'last_activity' => time(),
        ]);
    }

    /** Uma sessão autenticada a sério (a chave de login do guard no payload). */
    private function seedLoggedInSession(string $id, User $user): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => base64_encode(serialize([
                '_token' => str_repeat('t', 40),
                Auth::guard()->getName() => $user->getKey(),
            ])),
            'last_activity' => time(),
        ]);
    }

    /**
     * Cada pedido como se viesse de um browser diferente: sem o utilizador
     * guardado no guard, sem a sessão em memória do pedido anterior e só com
     * os cookies que se passam.
     */
    private function asFreshBrowser(array $cookies)
    {
        $this->resetRequestState();

        return $this->withCredentials()->withCookies($cookies);
    }

    /**
     * A app de teste reaproveita o guard, a sessão em memória (e o handler
     * `database`, que se lembra se a linha já existia) e o redirector, que
     * guarda a sessão com que nasceu. Num servidor cada pedido começa do zero.
     */
    private function resetRequestState(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        foreach (['session.store', 'redirect'] as $abstract) {
            $this->app->forgetInstance($abstract);
            Facade::clearResolvedInstance($abstract);
        }
        Facade::clearResolvedInstance('session');
        $this->defaultCookies = [];
    }

    /** Quem a app vê nesta sessão/cookie (null = visitante). */
    private function whoIs(array $cookies)
    {
        return $this->asFreshBrowser($cookies)->getJson('/sessao/utilizador')->assertOk();
    }

    private function changePassword(User $user, string $sessionId, array $extraCookies = [])
    {
        $this->resetRequestState();
        $request = $this->actingAs($user)
            ->withCookie(config('session.cookie'), $sessionId);
        foreach ($extraCookies as $name => $value) {
            $request = $request->withCookie($name, $value);
        }

        return $request->from('/profile')->put('/password', [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors()->assertRedirect('/profile');
    }

    public function test_changing_the_password_ends_other_sessions_and_rotates_remember_token(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $current = str_repeat('d', 40);
        $this->seedSession($current, $user);
        $this->seedSession(str_repeat('a', 40), $user);
        $this->seedSession(str_repeat('b', 40), $other);
        $oldToken = $user->remember_token;

        $response = $this->changePassword($user, $current);

        $this->assertDatabaseMissing('sessions', ['id' => str_repeat('a', 40)]);
        $this->assertDatabaseHas('sessions', ['id' => str_repeat('b', 40)]);
        $this->assertNotSame($oldToken, $user->refresh()->remember_token);

        // A sessão de quem mudou a password (a linha que já existia, com o
        // mesmo id) continua viva.
        $this->assertSame($current, session()->getId());
        $this->assertDatabaseHas('sessions', ['id' => $current, 'user_id' => $user->getKey()]);
        $this->assertAuthenticatedAs($user);
        // Sem cookie «lembrar-me» no pedido, não se emite nenhum.
        $response->assertCookieMissing(Auth::guard()->getRecallerName());
    }

    public function test_changing_the_password_reissues_the_remember_me_cookie_of_the_current_device(): void
    {
        $user = User::factory()->create();
        $current = str_repeat('e', 40);
        $this->seedSession($current, $user);
        $recaller = Auth::guard()->getRecallerName();

        $response = $this->changePassword($user, $current, [
            $recaller => $user->getKey().'|'.$user->remember_token.'|'.$user->password,
        ]);

        $user->refresh();
        $this->assertSame(
            $user->getKey().'|'.$user->remember_token.'|'.$user->password,
            $response->getCookie($recaller)?->getValue()
        );
    }

    public function test_a_garbage_or_foreign_remember_me_cookie_is_not_reissued(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $recaller = Auth::guard()->getRecallerName();

        $this->seedSession(str_repeat('f', 40), $user);
        $this->changePassword($user, str_repeat('f', 40), [$recaller => 'lixo'])
            ->assertCookieMissing($recaller);

        // Um cookie bem formado mas de outra pessoa também não.
        $second = User::factory()->create();
        $this->seedSession(str_repeat('g', 40), $second);
        $this->changePassword($second, str_repeat('g', 40), [
            $recaller => $other->getKey().'|'.$other->remember_token.'|'.$other->password,
        ])->assertCookieMissing($recaller);
    }

    public function test_resetting_the_password_ends_all_sessions_and_rotates_remember_token(): void
    {
        $user = User::factory()->create();
        $this->seedSession(str_repeat('c', 40), $user);
        $oldToken = $user->remember_token;
        $token = Password::createToken($user);

        $this->post('/redefinir-password', [
            'token' => $token,
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->getKey())->count());
        $this->assertNotSame($oldToken, $user->refresh()->remember_token);
    }

    public function test_reset_link_ignores_a_forged_host(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $appHost = parse_url(config('app.url'), PHP_URL_HOST);

        $this->post('http://evil.example/recuperar-password', ['email' => $user->email]);

        Notification::assertSentTo($user, CustomResetPasswordNotification::class, function ($notification) use ($user, $appHost) {
            $url = $notification->toMail($user)->viewData['url'];
            $this->assertSame($appHost, parse_url($url, PHP_URL_HOST));

            return true;
        });
    }

    public function test_set_password_link_ignores_the_request_root(): void
    {
        $user = User::factory()->create();
        $appHost = parse_url(config('app.url'), PHP_URL_HOST);
        URL::forceRootUrl('http://evil.example');

        $url = (new SetPasswordNotification('tok'))->toMail($user)->viewData['url'];

        $this->assertSame($appHost, parse_url($url, PHP_URL_HOST));
    }

    public function test_reset_submit_does_not_reveal_whether_the_account_exists(): void
    {
        $user = User::factory()->create();
        $payload = ['token' => 'x', 'password' => 'new-password', 'password_confirmation' => 'new-password'];

        $this->from('/redefinir-password/x')->post('/redefinir-password', $payload + ['email' => $user->email])
            ->assertSessionHasErrors('email');
        $known = session('errors')->get('email');

        $this->flushSession();
        $this->from('/redefinir-password/x')->post('/redefinir-password', $payload + ['email' => 'ninguem-7c1@invalid.example'])
            ->assertSessionHasErrors('email');
        $unknown = session('errors')->get('email');

        $this->assertSame($known, $unknown);
    }

    /**
     * Revisão do #913 (Vitor): entre apagar as outras sessões e rodar o
     * remember_token, um cookie «lembrar-me» antigo abria uma sessão nova
     * que ficava autenticada depois. Aqui o intervalo é reproduzido passo a
     * passo: a password já mudou e as sessões já foram apagadas, o token
     * ainda não.
     */
    public function test_a_remember_me_login_in_the_gap_of_a_password_change_does_not_survive(): void
    {
        $user = User::factory()->create();
        $recaller = Auth::guard()->getRecallerName();
        $stolenCookie = $user->getKey().'|'.$user->remember_token.'|'.$user->password;

        // O intervalo: hash novo na BD, sessões apagadas, token antigo.
        DB::table('users')->where('id', $user->getKey())->update(['password' => Hash::make('new-password')]);
        DB::table('sessions')->where('user_id', $user->getKey())->delete();

        $gap = $this->whoIs([$recaller => $stolenCookie]);
        $this->assertNull($gap->json('sessionUserId'), 'o cookie antigo não pode autenticar depois de a password mudar');
        $sessionId = $gap->getCookie(config('session.cookie'))?->getValue();

        // O passo seguinte da mudança: o token roda.
        DB::table('users')->where('id', $user->getKey())->update(['remember_token' => str_repeat('n', 60)]);

        // A sessão que o pedido do intervalo deixou não está autenticada.
        $this->assertNotNull($sessionId);
        $this->assertNull($this->whoIs([config('session.cookie') => $sessionId])->json('sessionUserId'));
    }

    /**
     * A outra ordem: o cookie antigo entra ANTES da mudança (a sessão nasce
     * com a password antiga) e a linha dela volta a ser escrita depois de a
     * mudança a apagar (um pedido que estava em curso; o handler `database`
     * grava a sessão inteira no fim do pedido). Continua sem valer.
     */
    public function test_a_session_opened_before_the_change_and_rewritten_after_it_does_not_survive(): void
    {
        $user = User::factory()->create();
        $current = str_repeat('h', 40);
        $this->seedLoggedInSession($current, $user);
        $recaller = Auth::guard()->getRecallerName();

        $before = $this->whoIs([$recaller => $user->getKey().'|'.$user->remember_token.'|'.$user->password]);
        $this->assertSame($user->getKey(), $before->json('sessionUserId'));
        $attackerId = $before->getCookie(config('session.cookie'))->getValue();
        $attackerRow = (array) DB::table('sessions')->where('id', $attackerId)->first();
        $this->assertNotEmpty($attackerRow);

        // O dono muda a password na sessão dele, pelo formulário.
        $this->asFreshBrowser([config('session.cookie') => $current])
            ->from('/profile')->put('/password', [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])->assertSessionHasNoErrors()->assertRedirect('/profile');
        $this->assertDatabaseMissing('sessions', ['id' => $attackerId]);

        // O pedido em curso volta a gravar a linha apagada.
        DB::table('sessions')->insert($attackerRow);

        $this->assertNull($this->whoIs([config('session.cookie') => $attackerId])->json('sessionUserId'));
        // Quem mudou a password continua dentro, no pedido seguinte.
        $this->assertSame($user->getKey(), $this->whoIs([config('session.cookie') => $current])->json('sessionUserId'));
    }

    public function test_a_stale_session_on_an_authenticated_page_goes_to_the_login(): void
    {
        $user = User::factory()->create();
        $sessionId = str_repeat('k', 40);
        $this->seedLoggedInSession($sessionId, $user);
        $this->assertSame($user->getKey(), $this->whoIs([config('session.cookie') => $sessionId])->json('sessionUserId'));

        DB::table('users')->where('id', $user->getKey())->update(['password' => Hash::make('new-password')]);

        $this->asFreshBrowser([config('session.cookie') => $sessionId])
            ->get(route('profile.edit'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('email');
    }

    /**
     * Pedido de recuperação: nada do que só acontece a contas que existem
     * (gerar o token, mandar o email) corre antes de a resposta sair, e em
     * mod_php a resposta liberta o cliente (Content-Length + Connection:
     * close). O tempo de resposta deixa de distinguir quem tem conta.
     */
    public function test_the_reset_link_is_sent_only_after_the_response(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $atResponse = null;
        Event::listen(RequestHandled::class, function () use (&$atResponse, $user) {
            $atResponse = [
                'tokens' => DB::table('password_reset_tokens')->where('email', $user->email)->count(),
                'sent' => Notification::sent($user, CustomResetPasswordNotification::class)->count(),
            ];
        });

        ReleaseClientEarly::$sapi = 'apache2handler';
        try {
            $response = $this->from('/recuperar-password')->post('/recuperar-password', ['email' => $user->email]);
        } finally {
            ReleaseClientEarly::$sapi = null;
        }

        $response->assertRedirect('/recuperar-password')->assertSessionHas('status', __('passwords.sent'));
        $this->assertSame(['tokens' => 0, 'sent' => 0], $atResponse);
        $this->assertSame('close', $response->headers->get('Connection'));
        $this->assertNotNull($response->headers->get('Content-Length'));

        // Depois da resposta, o envio aconteceu (o terminate do pedido).
        Notification::assertSentTo($user, CustomResetPasswordNotification::class);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', $user->email)->count());
    }

    public function test_the_reset_submit_is_throttled_per_ip(): void
    {
        $payload = ['token' => 'x', 'email' => 'ninguem-3d2@invalid.example', 'password' => 'new-password', 'password_confirmation' => 'new-password'];

        for ($i = 0; $i < 6; $i++) {
            $this->from('/redefinir-password/x')->post('/redefinir-password', $payload)->assertRedirect('/redefinir-password/x');
        }
        $this->from('/redefinir-password/x')->post('/redefinir-password', $payload)->assertStatus(429);

        // Outro IP tem o seu balde.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->from('/redefinir-password/x')->post('/redefinir-password', $payload)->assertRedirect('/redefinir-password/x');
    }
}
