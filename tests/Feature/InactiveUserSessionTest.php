<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserIsActive;
use App\Models\BusinessSector;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100349 — arquivar um utilizador (papel Inactive) terminava-lhe o acesso só
 * na página inicial (PR #402) e no formulário de login: com a sessão aberta
 * continuava a entrar em todas as outras rotas `auth`, e um cookie
 * «lembrar-me» saltava o LoginRequest. Agora:
 *  - o middleware EnsureUserIsActive (grupo web) desliga-o em qualquer rota;
 *  - passar a Inactive apaga as sessões guardadas e roda o remember_token.
 */
class InactiveUserSessionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function archive(User $user): void
    {
        $ceo = $this->userWithRole('CEO');
        $this->actingAs($ceo)
            ->post(route('staff.archive', $user->id))
            ->assertRedirect(route('staff'));
        Auth::logout();
        $this->assertTrue($user->fresh()->hasRole('Inactive'));
    }

    /** O cookie «lembrar-me» tal como o SessionGuard o emite: id|token|hash. */
    private function recallerCookie(User $user, string $token): array
    {
        return [Auth::guard('web')->getRecallerName() => $user->id.'|'.$token.'|'.$user->getAuthPassword()];
    }

    /** @return list<string> URIs GET sem parâmetros, no grupo web, atrás de `auth`. */
    private function authGetUris(): array
    {
        $uris = [];
        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || str_contains($route->uri(), '{')) {
                continue;
            }
            $mw = $route->gatherMiddleware();
            $isAuth = (bool) array_filter($mw, fn ($m) => is_string($m) && ($m === 'auth' || str_starts_with($m, 'auth:')));
            if ($isAuth && in_array('web', $mw, true)) {
                $uris[] = '/'.ltrim($route->uri(), '/');
            }
        }

        return array_values(array_unique($uris));
    }

    public function test_an_active_user_is_not_affected(): void
    {
        // Âncora: o mesmo percurso, sem arquivo, entra.
        $user = $this->userWithRole('Consultant');
        $this->actingAs($user)->get(route('homepage'))->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_open_session_is_ended_on_the_next_request_to_any_auth_route(): void
    {
        $user = $this->userWithRole('Consultant');
        $this->actingAs($user)->get(route('homepage'))->assertOk();   // âncora: a sessão entra

        $this->archive($user);
        $user = $user->fresh();

        $uris = $this->authGetUris();
        $this->assertGreaterThan(50, count($uris), 'a lista de rotas auth ficou vazia: o teste deixaria de testar');

        foreach ($uris as $uri) {
            $this->actingAs($user);
            $response = $this->get($uri);
            $this->assertSame(302, $response->getStatusCode(), "GET {$uri} deixou entrar um Inactive ({$response->getStatusCode()})");
            $response->assertRedirect(route('login'))
                ->assertSessionHasErrors(['email' => EnsureUserIsActive::MESSAGE]);
            $this->assertGuest();
            Auth::forgetGuards();
            $this->flushSession();
        }
    }

    public function test_inertia_writes_get_a_303_and_json_gets_a_403(): void
    {
        $user = $this->userWithRole('Inactive');

        $this->actingAs($user)
            ->withHeaders(['X-Inertia' => 'true'])
            ->patch(route('profile.update'), ['name' => 'X'])
            ->assertStatus(303)
            ->assertRedirect(route('login'));
        $this->assertGuest();

        Auth::forgetGuards();
        $this->flushHeaders();
        $this->actingAs($user)
            ->getJson(route('profile.edit'))
            ->assertStatus(403)
            ->assertJson(['message' => EnsureUserIsActive::MESSAGE]);
        $this->assertGuest();
    }

    public function test_remember_me_cookie_stops_working_after_archive(): void
    {
        $user = $this->userWithRole('Consultant');
        $token = Str::random(60);
        $user->forceFill(['remember_token' => $token])->saveQuietly();

        // Âncora: antes do arquivo, o cookie sozinho (sem sessão) entra.
        $this->withCookies($this->recallerCookie($user, $token))
            ->get(route('homepage'))
            ->assertOk();
        $this->assertAuthenticatedAs($user);
        Auth::logout();
        // O logout rodou-o na instância do guard; esta instância ainda tem o
        // valor antigo em memória (um forceFill não a sujaria): repõe na BD.
        DB::table('users')->where('id', $user->id)->update(['remember_token' => $token]);
        $this->assertSame($token, $user->fresh()->remember_token);
        Auth::forgetGuards();
        $this->flushSession();

        $this->archive($user);
        $this->assertNotSame($token, $user->fresh()->remember_token, 'arquivar tem de rodar o remember_token');
        Auth::forgetGuards();

        $this->withCookies($this->recallerCookie($user, $token))
            ->get(route('homepage'))
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_remember_me_login_passes_the_inactive_check_even_with_a_valid_token(): void
    {
        // Um Inactive cujo remember_token NÃO rodou (papel posto fora da
        // aplicação: importação, SQL). O cookie autentica — e o middleware
        // recusa na mesma: o login automático também passa pela verificação.
        $user = $this->userWithRole('Consultant');
        $token = Str::random(60);
        $user->forceFill(['remember_token' => $token])->saveQuietly();
        $inactiveId = DB::table('roles')->where('name', 'Inactive')->value('id');
        DB::table('model_has_roles')->where('model_id', $user->id)->update(['role_id' => $inactiveId]);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $this->withCookies($this->recallerCookie($user, $token))
            ->get(route('profile.edit'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => EnsureUserIsActive::MESSAGE]);
        $this->assertGuest();
    }

    public function test_archiving_deletes_the_users_stored_sessions_and_only_theirs(): void
    {
        config(['session.driver' => 'database']);

        $user = $this->userWithRole('Consultant');
        $other = $this->userWithRole('Consultant');
        foreach ([[$user, 'sess-a1'], [$user, 'sess-a2'], [$other, 'sess-b1']] as [$u, $id]) {
            DB::table('sessions')->insert([
                'id' => $id, 'user_id' => $u->id, 'ip_address' => '127.0.0.1',
                'user_agent' => 'phpunit', 'payload' => base64_encode(serialize([])), 'last_activity' => time(),
            ]);
        }
        // Âncora: as sessões existem antes.
        $this->assertSame(2, DB::table('sessions')->where('user_id', $user->id)->count());

        $this->archive($user);

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }

    public function test_changing_to_another_active_role_keeps_the_sessions(): void
    {
        // Só a passagem a Inactive termina sessões; uma promoção não.
        config(['session.driver' => 'database']);
        $user = $this->userWithRole('Consultant');
        $user->forceFill(['remember_token' => 'tok-antes'])->saveQuietly();
        DB::table('sessions')->insert([
            'id' => 'sess-p', 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit', 'payload' => base64_encode(serialize([])), 'last_activity' => time(),
        ]);

        $user->syncRoles(['TeamDirector']);

        $this->assertSame(1, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame('tok-antes', $user->fresh()->remember_token);
    }

    public function test_the_login_page_shows_the_message_without_a_redirect_loop(): void
    {
        // Um Inactive com a sessão aberta que abre o próprio login: é
        // desligado, volta ao login UMA vez, e o segundo pedido (já visitante)
        // desenha o login com a frase.
        $user = $this->userWithRole('Inactive');
        $this->actingAs($user)->get(route('login'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => EnsureUserIsActive::MESSAGE]);
        $this->assertGuest();
        Auth::forgetGuards();

        $this->get(route('login'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('errors.email', EnsureUserIsActive::MESSAGE));
    }

    public function test_a_public_page_opens_as_a_guest_for_a_stale_inactive_session(): void
    {
        // Um ex-colaborador com a sessão (ou o cookie) antigo que abre um
        // simulador público vê o simulador — como visitante — e não o login.
        $user = $this->userWithRole('Inactive');
        $this->actingAs($user)->get('/publico/simular/saude')->assertOk();
        $this->assertGuest();
    }

    public function test_api_session_routes_refuse_an_inactive_user(): void
    {
        // Âncora: um activo lê as suas políticas de comissão pela API.
        $active = $this->userWithRole('Consultant');
        $this->actingAs($active)->getJson('/api/commission-policies')->assertOk();
        Auth::forgetGuards();
        $this->flushSession();

        $user = $this->userWithRole('Inactive');
        $this->actingAs($user)->getJson('/api/commission-policies')
            ->assertStatus(403)
            ->assertJson(['message' => EnsureUserIsActive::MESSAGE]);
        $this->assertGuest();
    }

    public function test_re_archiving_an_inactive_user_does_not_end_sessions_again(): void
    {
        // Só a PASSAGEM a Inactive termina sessões. O spatie syncRoles tira
        // os papéis e chama assignRole: sem a guarda, o assignRole interno via
        // «sem papel → Inactive» e contava um re-arquivo como passagem.
        config(['session.driver' => 'database']);
        $user = $this->userWithRole('Consultant');
        $user->forceFill(['remember_token' => 'tok-antes'])->saveQuietly();

        // Âncora: a passagem a Inactive roda o token.
        $user->syncRoles(['Inactive']);
        $rotated = $user->fresh()->remember_token;
        $this->assertNotSame('tok-antes', $rotated);

        DB::table('sessions')->insert([
            'id' => 'sess-r', 'user_id' => $user->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit', 'payload' => base64_encode(serialize([])), 'last_activity' => time(),
        ]);
        $user->fresh()->syncRoles(['Inactive']);

        $this->assertSame($rotated, $user->fresh()->remember_token);
        $this->assertSame(1, DB::table('sessions')->where('user_id', $user->id)->count());
    }
}
