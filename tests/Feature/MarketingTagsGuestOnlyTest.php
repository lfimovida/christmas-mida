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
