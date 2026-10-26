<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\NoStoreForPages;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * LF-100558 — depois de terminar sessão, o Voltar do browser mostrava a cópia
 * guardada das páginas da pessoa anterior: nenhuma página HTML mandava
 * `no-store` (o `no-cache` por omissão do Laravel deixa o browser guardar).
 *
 * As páginas (HTML e respostas Inertia) saem com `no-store, private`, também
 * as de visitante (viram documentos com sessão ao entrar, sem recarregar);
 * ficheiros, PDF, streams e JSON de API não mudam. E o endpoint que a guarda do histórico
 * (lib/historyGuard.js) usa para saber quem está na sessão.
 */
class AuthenticatedPagesNoStoreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Rotas só do teste, no grupo `web` (onde o middleware está ligado).
        Route::middleware('web')->group(function () {
            Route::get('/__lf100558/html', fn () => response('<html><body>NIF 123456789</body></html>'));
            Route::get('/__lf100558/pdf', fn () => response('%PDF-1.4', 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="proposta.pdf"',
                'Cache-Control' => 'private, max-age=60',
            ]));
            Route::get('/__lf100558/download', function () {
                $path = tempnam(sys_get_temp_dir(), 'lf100558');
                file_put_contents($path, 'a,b');

                return response()->download($path, 'export.csv')->deleteFileAfterSend();
            });
            Route::get('/__lf100558/attachment', fn () => response('<html>anexo</html>', 200, [
                'Content-Type' => 'text/html',
                'Content-Disposition' => 'attachment; filename="pagina.html"',
            ]));
            Route::get('/__lf100558/stream', fn () => response()->streamDownload(fn () => print('x'), 'x.txt'));
            Route::get('/__lf100558/json', fn () => response()->json(['ok' => true]));
        });
    }

    private function assertNoStore($response): void
    {
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    private function assertNotNoStore($response): void
    {
        $this->assertStringNotContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_authenticated_html_page_is_no_store(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/__lf100558/html');

        $response->assertOk();
        $this->assertNoStore($response);
    }

    public function test_real_authenticated_inertia_page_is_no_store_on_first_load_and_on_xhr(): void
    {
        $user = User::factory()->create();

        $html = $this->actingAs($user)->get(route('profile.edit'));
        $html->assertOk();
        $this->assertNoStore($html);

        $version = (new HandleInertiaRequests())->version(Request::create('/')) ?? '';
        $xhr = $this->actingAs($user)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => $version])
            ->get(route('profile.edit'));
        $xhr->assertOk();
        $xhr->assertHeader('X-Inertia', 'true');
        $this->assertNoStore($xhr);
    }

    /**
     * Validação no Chrome do #754: A entrou em /iniciar-sessao por Inertia, o
     * documento ficou o do login (`no-cache`) e foi para a bfcache já com as
     * páginas de A; depois de A sair e B entrar, o Voltar mostrou a página
     * inicial de A. As páginas de visitante também saem com `no-store`.
     */
    public function test_guest_pages_are_no_store_too_because_they_become_signed_in_documents(): void
    {
        $this->assertNoStore($this->get('/__lf100558/html'));

        $login = $this->get(route('login'));
        $login->assertOk();
        $this->assertNoStore($login);

        $welcome = $this->get(route('welcome'));
        $welcome->assertOk();
        $this->assertNoStore($welcome);
    }

    public function test_files_pdf_streams_and_json_are_left_alone(): void
    {
        $user = User::factory()->create();

        $pdf = $this->actingAs($user)->get('/__lf100558/pdf');
        $this->assertSame('max-age=60, private', $pdf->headers->get('Cache-Control'), 'o PDF fica como o controlador o deixou');

        foreach (['/__lf100558/download', '/__lf100558/attachment', '/__lf100558/stream', '/__lf100558/json'] as $uri) {
            $this->assertNotNoStore($this->actingAs($user)->get($uri));
        }
    }

    public function test_middleware_is_in_the_web_group(): void
    {
        $this->assertContains(NoStoreForPages::class, app('router')->getMiddlewareGroups()['web']);
    }

    public function test_session_user_endpoint_says_who_is_signed_in_and_is_never_cached(): void
    {
        $this->assertSame('/sessao/utilizador', route('session.user', absolute: false));

        $guest = $this->getJson(route('session.user'));
        $guest->assertOk()->assertExactJson(['sessionUserId' => null]);
        $this->assertNoStore($guest);

        $user = User::factory()->create();
        $signedIn = $this->actingAs($user)->getJson(route('session.user'));
        $signedIn->assertOk()->assertExactJson(['sessionUserId' => $user->id]);
        $this->assertNoStore($signedIn);
    }

    public function test_session_user_endpoint_is_throttled_per_user_and_per_ip(): void
    {
        Cache::flush();
        $this->assertContains('throttle:session-user', app('router')->getRoutes()->getByName('session.user')->gatherMiddleware());

        for ($i = 0; $i < 60; $i++) {
            $this->getJson(route('session.user'))->assertOk();
        }
        $this->getJson(route('session.user'))->assertStatus(429);

        // Outro balde: quem tem sessão conta pelo id, não pelo IP dos visitantes.
        $user = User::factory()->create();
        $this->actingAs($user)->getJson(route('session.user'))->assertOk()->assertExactJson(['sessionUserId' => $user->id]);
    }

    public function test_json_logout_ends_the_session_without_a_redirect(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson(route('logout'));

        $response->assertNoContent();
        $this->assertGuest();
    }
}
