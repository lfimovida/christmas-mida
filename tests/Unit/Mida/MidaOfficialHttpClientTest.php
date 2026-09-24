<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\External\MidaOfficialHttpClient;
use App\Services\Mida\External\MidaOfficialSourceBlocked;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class MidaOfficialHttpClientTest extends TestCase
{
    public function test_url_normalization_rejects_other_hosts_credentials_and_http(): void
    {
        $client = new MidaOfficialHttpClient;
        $hosts = ['www.impic.pt'];

        $this->assertSame(
            'https://www.impic.pt/docs/a.pdf',
            $client->normalizeUrl('/docs/a.pdf', 'https://www.impic.pt/lista', $hosts)
        );
        $this->assertNull($client->normalizeUrl('https://evil.test/a.pdf', 'https://www.impic.pt/lista', $hosts));
        $this->assertNull($client->normalizeUrl('http://www.impic.pt/a.pdf', 'https://www.impic.pt/lista', $hosts));
        $this->assertNull($client->normalizeUrl('https://user@www.impic.pt/a.pdf', 'https://www.impic.pt/lista', $hosts));
    }

    public function test_redirect_to_an_untrusted_host_is_not_followed(): void
    {
        Http::fake([
            'https://www.impic.pt/lista' => Http::response('', 302, ['Location' => 'https://evil.test/a']),
        ]);

        try {
            (new MidaOfficialHttpClient)->getHtml('https://www.impic.pt/lista', ['www.impic.pt']);
            $this->fail('Unsafe redirect was followed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não autorizado', $exception->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_pdf_download_requires_pdf_signature(): void
    {
        Http::fake(['https://www.impic.pt/a.pdf' => Http::response('<html>not a pdf</html>')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('assinatura PDF');
        (new MidaOfficialHttpClient)->downloadPdf('https://www.impic.pt/a.pdf', ['www.impic.pt'], 'impic');
    }

    public function test_an_f5_shape_challenge_is_reported_as_a_block_not_as_a_page(): void
    {
        // asf.com.pt answers 200 with this interstitial for every path, robots.txt
        // included, so a naive client would hand the parser a "valid" empty page.
        Http::fake(['https://www.asf.com.pt/lista' => Http::response(
            '<html><head><script>window["bobcmn"] = "1011101";</script></head><body></body></html>',
            200,
            ['Content-Type' => 'text/html']
        )]);

        $this->expectException(MidaOfficialSourceBlocked::class);
        $this->expectExceptionMessage('F5/Shape bot defense');
        (new MidaOfficialHttpClient)->getHtml('https://www.asf.com.pt/lista', ['www.asf.com.pt']);
    }

    public function test_a_cloudflare_challenge_is_reported_as_a_block_not_as_an_http_error(): void
    {
        Http::fake(['https://www.bportugal.pt/publicacoes' => Http::response(
            '<html><body>A rever a segurança da sua ligação antes de prosseguir</body></html>',
            403,
            ['Content-Type' => 'text/html', 'Cf-Mitigated' => 'challenge']
        )]);

        $this->expectException(MidaOfficialSourceBlocked::class);
        $this->expectExceptionMessage('Cloudflare managed challenge');
        (new MidaOfficialHttpClient)->getHtml('https://www.bportugal.pt/publicacoes', ['www.bportugal.pt']);
    }

    public function test_a_real_official_page_is_not_mistaken_for_a_challenge(): void
    {
        Http::fake(['https://www.impic.pt/lista' => Http::response(
            '<html><body><a href="/a.pdf">Circular Informativa n.º 01/IMPIC/2026</a></body></html>',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8']
        )]);

        $this->assertStringContainsString(
            'Circular Informativa',
            (new MidaOfficialHttpClient)->getHtml('https://www.impic.pt/lista', ['www.impic.pt'])
        );
    }

    /**
     * The +URL in a crawler's User-Agent is how a site operator reaches whoever is
     * fetching their pages. It was pointing at lfseguros.pt, a domain L&F does not own
     * — this repo already records that mistake elsewhere (a #209 contact address on the
     * same non-existent domain). An unreachable contact address on an automated fetcher
     * against state and regulator sites is worse than none: it looks like an answer.
     */
    public function test_requests_identify_themselves_with_a_contactable_address(): void
    {
        Http::fake(['https://www.impic.pt/lista' => Http::response('<html><body>ok</body></html>', 200)]);

        (new MidaOfficialHttpClient)->getHtml('https://www.impic.pt/lista', ['www.impic.pt']);

        Http::assertSent(function ($request) {
            $agent = $request->header('User-Agent')[0] ?? '';

            return str_contains($agent, 'LF-Mida')
                && str_contains($agent, 'lfimovida.pt')
                && ! str_contains($agent, 'lfseguros.pt');
        });
    }

    public function test_a_transient_server_error_is_retried_but_a_client_error_is_not(): void
    {
        Http::fake([
            'https://www.impic.pt/instavel' => Http::sequence()
                ->push('', 500)
                ->push('<html><body>listagem</body></html>', 200, ['Content-Type' => 'text/html']),
            'https://www.impic.pt/ausente' => Http::response('', 404),
        ]);

        $client = new MidaOfficialHttpClient;
        $this->assertStringContainsString('listagem', $client->getHtml('https://www.impic.pt/instavel', ['www.impic.pt']));

        try {
            $client->getHtml('https://www.impic.pt/ausente', ['www.impic.pt']);
            $this->fail('A 404 was retried instead of being reported.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 404', $exception->getMessage());
        }

        Http::assertSentCount(3);
    }

    public function test_redirect_loops_stop_at_the_configured_ceiling(): void
    {
        Http::fake([
            'https://www.impic.pt/loop' => Http::response('', 302, ['Location' => '/loop']),
        ]);

        try {
            (new MidaOfficialHttpClient)->getHtml('https://www.impic.pt/loop', ['www.impic.pt']);
            $this->fail('The redirect loop should have been stopped.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Demasiados redirecionamentos', $exception->getMessage());
        }

        Http::assertSentCount(6);
    }

    public function test_connect_timeout_is_applied_to_official_requests(): void
    {
        config(['services.mida.external.connect_timeout_seconds' => 7]);
        $pending = Mockery::mock(PendingRequest::class);
        $pending->shouldReceive('withHeaders')->once()->andReturnSelf();
        $pending->shouldReceive('connectTimeout')->once()->with(7)->andReturnSelf();
        $pending->shouldReceive('timeout')->once()->andReturnSelf();
        $pending->shouldReceive('retry')->once()->andReturnSelf();
        $pending->shouldReceive('get')->once()->andReturn(new Response(new PsrResponse(
            200,
            ['Content-Type' => 'text/html'],
            '<html><body>Documento oficial</body></html>'
        )));
        Http::shouldReceive('withOptions')->once()->andReturn($pending);

        $html = (new MidaOfficialHttpClient)->getHtml('https://www.impic.pt/lista', ['www.impic.pt']);

        $this->assertStringContainsString('Documento oficial', $html);
    }

    public function test_external_pdf_download_enforces_the_size_limit(): void
    {
        config(['services.mida.external.max_pdf_bytes' => 8]);
        Http::fake([
            'https://www.impic.pt/a.pdf' => Http::response('%PDF-content-too-long'),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('tamanho máximo');
        (new MidaOfficialHttpClient)->downloadPdf('https://www.impic.pt/a.pdf', ['www.impic.pt'], 'impic');
    }
}
