<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100369 G3/G5/G6 — o HTML do SERVIDOR já traz título, descrição e Open
 * Graph. Os crawlers de pré-visualização (WhatsApp, Facebook, LinkedIn) não
 * correm JS: antes viam «LF Seguros WEB», sem descrição nem imagem.
 */
class ServerPageMetaTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_public_homepage_ships_its_meta_in_the_html(): void
    {
        $html = $this->get('/inicio')->assertOk()->getContent();

        $this->assertStringContainsString('<html lang="pt-PT">', $html);
        $this->assertMatchesRegularExpression('/<title inertia>Seguros, intermediação de crédito e imobiliário - Grupo L&amp;F<\/title>/u', $html);
        $this->assertMatchesRegularExpression('/<meta inertia name="description" content="Seguros de vida, saúde e acidentes pessoais[^"]+">/u', $html);
        $this->assertMatchesRegularExpression('/<meta inertia property="og:image" content="[^"]+\/img\/og-default\.png">/', $html);
        $this->assertMatchesRegularExpression('/<link inertia rel="canonical" href="[^"]+\/inicio">/', $html);
        $this->assertStringNotContainsString('name="robots"', $html);
        $this->assertStringNotContainsString('fonts.cdnfonts.com', $html, 'G10 — o link partido saiu');
        $this->assertStringContainsString('rel="apple-touch-icon"', $html);
    }

    public function test_the_login_page_is_noindex_and_has_no_canonical(): void
    {
        $html = $this->get('/iniciar-sessao')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<title inertia>Iniciar sessão - Grupo L&amp;F<\/title>/u', $html);
        $this->assertStringContainsString('<meta inertia name="robots" content="noindex, nofollow">', $html);
        $this->assertStringNotContainsString('rel="canonical"', $html);
    }

    public function test_the_sitemap_lists_indexable_public_pages_only(): void
    {
        $response = $this->get('/sitemap.xml')->assertOk();
        $this->assertStringStartsWith('application/xml', $response->headers->get('Content-Type'));
        $xml = $response->getContent();

        $this->assertStringContainsString('<loc>' . route('welcome') . '</loc>', $xml);
        $this->assertStringContainsString('<loc>' . route('credit-simulator.public') . '</loc>', $xml);
        $this->assertStringNotContainsString(route('login'), $xml);
        $this->assertStringNotContainsString('/publico/rgpd', $xml);
    }
}
