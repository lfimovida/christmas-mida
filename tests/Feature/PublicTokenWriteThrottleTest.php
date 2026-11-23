<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * LF-100876 — as escritas por link com token (sem sessão) têm um tecto por
 * link e por IP, como a proposta e o CPCV já tinham. Sem isso, quem tivesse um
 * link podia encher o disco ou remexer uploads sem limite.
 */
class PublicTokenWriteThrottleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Rede para rotas futuras: nenhuma rota de escrita com {token} sem um
     * throttle. Uma rota nova que se esqueça disto fica vermelha aqui.
     */
    public function test_every_token_write_route_is_throttled(): void
    {
        $missing = collect(app('router')->getRoutes())
            ->filter(fn ($r) => str_contains($r->uri(), '{token}')
                && array_intersect($r->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']))
            ->reject(fn ($r) => collect($r->gatherMiddleware())
                // o limitador de leituras do grupo /publico não conta: não limita escritas
                ->contains(fn ($m) => is_string($m) && str_starts_with($m, 'throttle:') && $m !== 'throttle:public-token-view'))
            ->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())
            ->values()
            ->all();

        $this->assertSame([], $missing, 'Rotas de escrita com {token} sem throttle');
    }

    /** As rotas do cartão têm o limitador certo (upload vs ação de um clique). */
    public function test_the_card_routes_use_the_new_limiters(): void
    {
        $byName = collect(app('router')->getRoutes())->keyBy(fn ($r) => $r->getName());

        foreach (['public.docs.upload', 'public.docs.delete', 'public.real-estate-property-docs.upload',
            'public.real-estate-property-docs.delete', 'public.real-estate-listing-contract.upload'] as $name) {
            $this->assertContains('throttle:public-token-upload', $byName[$name]->gatherMiddleware(), $name);
        }
        foreach (['public.rgpd.accept', 'public.real-estate-rgpd.accept', 'public.real-estate-rgpd.reject', 'public.insurance-rgpd.accept', 'public.insurance-rgpd.reject',
            'public.real-estate-property-docs.submit', 'public.docs.submit', 'public.docs.property-submit',
            'public.bank-choice.choose', 'public.real-estate-offer-choice.choose'] as $name) {
            $this->assertContains('throttle:public-token-action', $byName[$name]->gatherMiddleware(), $name);
        }
    }

    /**
     * Comportamento: 30 uploads por minuto no mesmo link, o 31.º é 429. O
     * throttle corre antes do controlador, por isso um token que não existe
     * (404) também gasta o balde — é o que impede martelar o endpoint.
     */
    public function test_uploads_on_one_link_stop_at_30_per_minute(): void
    {
        $token = Str::random(64);
        $url = "/publico/docs/{$token}/upload";

        for ($i = 0; $i < 30; $i++) {
            $this->post($url)->assertNotFound();
        }
        $this->post($url)->assertStatus(429);

        // outro link no mesmo IP continua a passar (balde por link)
        $this->post('/publico/docs/'.Str::random(64).'/upload')->assertNotFound();
    }

    /** Variar o token não abre baldes sem fim: 120 por minuto no IP. */
    public function test_rotating_tokens_hits_the_ip_ceiling(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->post('/publico/docs/'.Str::random(64).'/upload')->assertNotFound();
        }
        $this->post('/publico/docs/'.Str::random(64).'/upload')->assertStatus(429);
    }

    /** Ações de um clique: 10 por minuto no mesmo link. */
    public function test_one_click_actions_stop_at_10_per_minute(): void
    {
        $url = '/publico/rgpd/'.Str::random(64).'/aceitar';

        for ($i = 0; $i < 10; $i++) {
            $this->post($url)->assertNotFound();
        }
        $this->post($url)->assertStatus(429);
    }

    /** Leituras: 120 GET por minuto por IP nas páginas com token (adivinhar links). */
    public function test_token_page_reads_have_an_ip_ceiling(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->get('/publico/rgpd/'.Str::random(64))->assertNotFound();
        }
        $this->get('/publico/rgpd/'.Str::random(64))->assertStatus(429);
    }

    /** HEAD conta para o mesmo tecto: não é um atalho à volta do limite de leituras. */
    public function test_head_requests_share_the_read_ceiling(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->call('HEAD', '/publico/rgpd/'.Str::random(64))->assertNotFound();
        }
        $this->get('/publico/rgpd/'.Str::random(64))->assertStatus(429);
    }

    /** O limitador de leituras não toca nos simuladores públicos do mesmo grupo. */
    public function test_the_read_ceiling_ignores_routes_without_a_token(): void
    {
        $limit = RateLimiter::limiter('public-token-view')(
            tap(\Illuminate\Http\Request::create('/publico/simular/vida-pleno', 'GET'), function ($r) {
                $r->setRouteResolver(fn () => app('router')->getRoutes()->match($r));
            })
        );
        $this->assertSame(PHP_INT_MAX, $limit->maxAttempts, 'Limit::none() esperado sem {token}');
    }

    /** Referrer-Policy: no-referrer nas respostas das rotas com token, mesmo num 404. */
    public function test_token_routes_send_no_referrer(): void
    {
        $this->get('/publico/docs/'.Str::random(64))->assertHeader('Referrer-Policy', 'no-referrer');
        $this->post('/publico/docs/'.Str::random(64).'/upload')->assertHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * The 429 page is a full HTML page with a «home» link: it must carry the
     * no-referrer header too, or that click hands the token URL to the next
     * page (and its marketing tags) as referrer.
     */
    public function test_a_429_on_a_token_route_still_sends_no_referrer(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->get('/publico/rgpd/'.Str::random(64))->assertNotFound();
        }
        $this->get('/publico/rgpd/'.Str::random(64))
            ->assertStatus(429)
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $url = '/publico/docs/'.Str::random(64).'/upload';
        for ($i = 0; $i < 30; $i++) {
            $this->post($url);
        }
        $this->post($url)
            ->assertStatus(429)
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * A client picking more than 30 files: the page uploads one by one through
     * Inertia, and the extra ones get the field error the page already shows,
     * not a raw 429 page in a modal each.
     */
    public function test_an_inertia_upload_over_the_limit_gets_a_field_error(): void
    {
        $url = '/publico/docs/'.Str::random(64).'/upload';
        for ($i = 0; $i < 30; $i++) {
            $this->post($url)->assertNotFound();
        }

        $this->from('/publico/docs/x')
            ->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->post($url)
            ->assertRedirect()
            ->assertSessionHasErrors(['file' => 'Está a enviar muitos ficheiros seguidos. Aguarde um minuto e carregue os restantes.']);
    }

    /**
     * A chave do balde leva um hash do token, nunca o token em claro. Desligamos
     * o md5 do Laravel (shouldHashKeys) para ver a chave como ela é guardada.
     */
    public function test_bucket_keys_never_hold_the_raw_token(): void
    {
        ThrottleRequests::shouldHashKeys(false);
        try {
            $token = Str::random(64);
            $this->post("/publico/docs/{$token}/upload")->assertNotFound();

            $this->assertSame(1, RateLimiter::attempts('public-token-upload:token-upload:'.hash('sha256', $token)));
            $this->assertSame(0, RateLimiter::attempts('public-token-upload:token-upload:'.$token));
        } finally {
            ThrottleRequests::shouldHashKeys(true);
        }
    }
}
