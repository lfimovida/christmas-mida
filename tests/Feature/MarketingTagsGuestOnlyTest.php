<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1135 — os IDs das tags de marketing só são publicados a visitantes.
 *
 * Com as enhanced conversions ligadas, o gtag lê os campos dos formulários
 * (emails) à medida que se escreve e envia-os para a Google. Numa sessão
 * autenticada esses campos são dados de CLIENTES escritos pela staff, e o
 * consentimento de cookies da staff não os cobre. Sem IDs na página, o
 * tracking.js não tem o que carregar, mesmo que alguém aceite o banner.
 */
class MarketingTagsGuestOnlyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        config([
            'tracking.google_ads_id' => 'AW-TESTE-1135',
            'tracking.google_ads_conversion_label' => 'ROTULO-TESTE-1135',
            'tracking.meta_pixel_id' => 'PIXEL-TESTE-1135',
        ]);
    }

    public function test_a_visitor_gets_the_tag_ids_for_the_consent_gate(): void
    {
        $this->get(route('cookies'))
            ->assertOk()
            ->assertSee('AW-TESTE-1135', false)
            ->assertSee('ROTULO-TESTE-1135', false)
            ->assertSee('PIXEL-TESTE-1135', false);
    }

    /**
     * O blade é metade da guarda; a outra metade é a ligação no `app.jsx`, e
     * essa não tem como ser exercitada por um teste de HTTP: é o que DESLIGA
     * uma tag já carregada quando um visitante entra na conta sem a página
     * recarregar (o login é uma visita XHR). Apagá-la deixava tudo verde.
     *
     * O caminho da prop usa optional chaining, por isso um caminho errado
     * degrada para "visitante" — o lado inseguro. Daí a guarda de código-fonte.
     */
    public function test_the_front_end_wires_the_tracking_to_the_session(): void
    {
        $app = file_get_contents(resource_path('js/app.jsx'));

        // O estado de sessão vem do store da página actual (LF-100276): o
        // `initialPage` é a fotografia do primeiro carregamento, e o store
        // segue também as visitas sem `navigate` (login que volta ao mesmo URL).
        $this->assertStringContainsString(
            'const signedIn = () => getLivePageProps().authUserId != null;',
            $app,
            'O tracking tem de saber se a página actual é de uma sessão autenticada.',
        );
        $this->assertStringContainsString(
            'initTracking({ authenticated: signedIn() })',
            $app,
            'O initTracking tem de arrancar a saber se a página é de uma sessão autenticada.',
        );
        $this->assertStringContainsString(
            'subscribeLivePageProps(() => setTrackingAuthenticated(signedIn()))',
            $app,
            'Sem isto, uma tag carregada como visitante sobrevive ao login.',
        );
        $this->assertStringNotContainsString('initialPage?.props', $app);
    }

    /**
     * A guarda acima lê `authUserId`; se a chave mudar de nome no servidor, o
     * `!= null` degrada para "visitante" — o lado inseguro. Prova-se aqui que
     * uma página autenticada a publica com o id, e a de visitante com null.
     */
    public function test_the_shared_props_carry_the_signed_in_user_id_the_tracking_reads(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('cookies'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('authUserId', $user->id));

        auth()->logout();

        $this->get(route('cookies'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('authUserId', null));
    }

    public function test_a_signed_in_session_gets_no_tag_ids(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('cookies'))
            ->assertOk()
            ->assertSee('window.__lfTracking = {}', false)
            ->assertDontSee('AW-TESTE-1135', false)
            ->assertDontSee('ROTULO-TESTE-1135', false)
            ->assertDontSee('PIXEL-TESTE-1135', false);
    }
}
