<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * LF-100657 (auditoria #59) — o /copiar-link público mostrava e copiava
 * qualquer URL http(s) numa página com o logótipo da L&F. Agora só aceita o
 * nosso host (o do APP_URL ou o do pedido) ou o URL exato das avaliações.
 */
class CopyLinkDestinationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => false, 'app.url' => 'https://lf-app.example']);
    }

    private function copyLink(string $url)
    {
        return $this->get('https://lf-app.example/copiar-link?url=' . rawurlencode($url));
    }

    public function test_an_external_url_is_refused(): void
    {
        $this->copyLink('https://attacker.example/consentimento')
            ->assertStatus(400)
            ->assertDontSee('attacker.example', false);
    }

    public function test_userinfo_that_looks_like_our_host_is_refused(): void
    {
        $this->copyLink('https://lf-app.example@attacker.example/x')->assertStatus(400);
        $this->copyLink('https://lf-app.example.attacker.example/x')->assertStatus(400);
        $this->copyLink('https://attacker.example/?lf-app.example')->assertStatus(400);
    }

    public function test_a_script_scheme_is_still_refused(): void
    {
        $this->copyLink('javascript:alert(1)')->assertStatus(400);
    }

    public function test_a_url_on_our_own_host_still_opens(): void
    {
        // O que os emails de RGPD e de documentos passam: uma rota da aplicação.
        $this->copyLink('https://lf-app.example/publico/rgpd/tok-dummy-123')
            ->assertOk()
            ->assertSee('https://lf-app.example/publico/rgpd/tok-dummy-123', false);

        $this->copyLink('https://www.lf-app.example/publico/docs/tok-dummy-456')->assertOk();
    }

    public function test_the_request_host_counts_as_ours_too(): void
    {
        // Em modo sync o email é construído no pedido: o route() usa o host dele.
        $this->get('https://outro-host-da-app.example/copiar-link?url=' . rawurlencode('https://outro-host-da-app.example/publico/rgpd/tok'))
            ->assertOk();
    }

    public function test_the_review_url_from_the_client_emails_still_opens(): void
    {
        $review = config('app.google_review_url');
        $this->assertNotEmpty($review);

        $this->copyLink($review)->assertOk()->assertSee($review, false);
        // Só o URL exato: outro caminho no mesmo domínio não.
        $this->copyLink('https://g.page/r/outro/review')->assertStatus(400);
    }
}
