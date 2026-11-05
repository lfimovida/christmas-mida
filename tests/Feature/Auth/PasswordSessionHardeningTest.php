<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\CustomResetPasswordNotification;
use App\Notifications\SetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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

    private function changePassword(User $user, string $sessionId, array $extraCookies = [])
    {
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
}
