<?php

namespace Tests\Unit;

use App\Services\Mida\MidaErrorReporter;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\ExceptionDataBag;

/**
 * LF-100645 (auditoria #33) — o before_send do SDK do Sentry/GlitchTip aplica a
 * mesma redação dos logs (LF-100153) às exceções não tratadas.
 */
class SentryQueryExceptionRedactionTest extends TestCase
{
    public function test_query_exception_reaches_the_sdk_without_email_or_nif(): void
    {
        $email = 'cliente.teste@invalid.example';
        $nif = '123456789';
        $pdo = new \PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '{$email}' for key 'users_email_unique'");
        $query = new QueryException(
            'mysql',
            'insert into `users` (`email`, `nif`) values (?, ?)',
            [$email, $nif],
            $pdo,
        );

        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag($query)]);

        $sent = MidaErrorReporter::boundedEvent($event);

        $payload = json_encode(array_map(fn ($e) => $e->getValue(), $sent->getExceptions()));
        $this->assertStringNotContainsString($email, $payload);
        $this->assertStringNotContainsString($nif, $payload);
        $this->assertStringContainsString('insert into `users`', $payload);
    }

    private const TOKEN = 'aB3dEf9GhIjKlMnOpQrStUvWxYz0123456789ABCdefGHIjklMNOpqrSTUvwxyz01';

    /** Cada canal do evento do servidor: url, query_string, Referer/Origin, breadcrumb, extra e contexts. */
    public function test_public_link_code_and_client_data_leave_every_server_channel(): void
    {
        $t = self::TOKEN;
        $event = Event::createEvent();
        $event->setRequest([
            'url'          => "https://lf.example/publico/docs/{$t}/upload",
            'query_string' => 'email=cliente.teste%40invalid.example&signature=abc123def&x=1',
            'headers'      => [
                'Referer' => ["https://lf.example/publico/rgpd/{$t}"],
                'Origin'  => 'https://lf.example',
            ],
        ]);
        $event->setBreadcrumb([
            new \Sentry\Breadcrumb(\Sentry\Breadcrumb::LEVEL_INFO, \Sentry\Breadcrumb::TYPE_DEFAULT, 'log', "Enviado para cliente.teste@invalid.example NIF 123456789 em /publico/escolha/{$t}", [
                'url' => "/publico/docs/{$t}", 'email' => 'cliente.teste@invalid.example',
            ]),
        ]);
        $event->setExtra(['link' => "/publico/docs/{$t}", 'nif' => '123456789', 'nota' => 'cliente.teste@invalid.example']);
        $event->setContext('app', ['url' => "/publico/rgpd/{$t}", 'holder_name' => 'Nome Teste']);
        $event->setTransaction("/publico/docs/{$t}/upload");

        $sent = MidaErrorReporter::boundedEvent($event);

        $dump = json_encode([
            $sent->getRequest(), $sent->getTransaction(), $sent->getExtra(), $sent->getContexts(),
            array_map(fn ($b) => [$b->getMessage(), $b->getMetadata()], $sent->getBreadcrumbs()),
        ]);
        foreach ([$t, 'invalid.example', '123456789', 'abc123def', 'Nome Teste'] as $leak) {
            $this->assertStringNotContainsString($leak, $dump, "vazou: {$leak}");
        }
        $this->assertSame("https://lf.example/publico/docs/:token/upload", $sent->getRequest()['url']);
        $this->assertSame('https://lf.example', $sent->getRequest()['headers']['Origin']);
    }

    /** As transações (traces 0.1 no DEV) levam o mesmo pedido, Referer e spans; e têm o seu gancho em config/sentry.php. */
    public function test_transaction_hook_scrubs_request_and_spans(): void
    {
        $config = require dirname(__DIR__, 2).'/config/sentry.php';
        $this->assertSame([MidaErrorReporter::class, 'boundedTransaction'], $config['before_send_transaction']);

        $t = self::TOKEN;
        $span = new \Sentry\Tracing\Span();
        $span->setDescription("GET https://x.example/publico/docs/{$t}?email=a%40b.pt");
        $span->setData(['http.url' => "/publico/docs/{$t}", 'url' => "/publico/rgpd/{$t}"]);
        $event = Event::createTransaction();
        $event->setTransaction("/publico/docs/{$t}");
        $event->setRequest(['url' => "https://lf.example/publico/docs/{$t}", 'headers' => ['Referer' => ["https://lf.example/publico/escolha/{$t}"]]]);
        $event->setSpans([$span]);

        $sent = MidaErrorReporter::boundedTransaction($event);

        $this->assertSame(Event::createTransaction()->getType(), $sent->getType());
        $dump = json_encode([$sent->getRequest(), $sent->getTransaction(), $span->getDescription(), $span->getData()]);
        $this->assertStringNotContainsString($t, $dump);
        $this->assertStringNotContainsString('a%40b.pt', $dump);
    }

    public function test_route_pattern_transaction_names_keep_their_grouping(): void
    {
        $this->assertSame('/publico/docs/{token}', \App\Support\PublicTokenScrubber::scrub('/publico/docs/{token}'));
        $this->assertSame('/publico/docs/{token}/upload', \App\Support\PublicTokenScrubber::scrub('/publico/docs/{token}/upload'));
    }

    public function test_scrubber_rules_for_reset_verify_and_literal_subpaths(): void
    {
        $t = self::TOKEN;
        $this->assertSame('/redefinir-password/:token?email=[Filtered]', \App\Support\PublicTokenScrubber::scrub("/redefinir-password/{$t}?email=a%40b.pt"));
        $this->assertSame('/verificar-email/:id/:hash?expires=1&signature=[Filtered]', \App\Support\PublicTokenScrubber::scrub('/verificar-email/12/abcdef0123?expires=1&signature=zzz'));
        $this->assertSame('/publico/simulacoes/consulta/15', \App\Support\PublicTokenScrubber::scrub('/publico/simulacoes/consulta/15'));
        $this->assertSame('/publico/simulacoes/acesso/:token', \App\Support\PublicTokenScrubber::scrub("/publico/simulacoes/acesso/{$t}"));
        $this->assertSame('/publico/simulacoes/:token', \App\Support\PublicTokenScrubber::scrub("/publico/simulacoes/{$t}"));
        $this->assertSame('/marketing/confirmar/:token', \App\Support\PublicTokenScrubber::scrub("/marketing/confirmar/{$t}"));
    }

    /** A lista de prefixos do PHP e a do JS (resources/js/lib/sentryScrub.js) são a mesma. */
    public function test_php_and_js_scrubbers_share_the_prefix_list(): void
    {
        $js = file_get_contents(dirname(__DIR__, 2).'/resources/js/lib/sentryScrub.js');
        preg_match('/TOKEN_PREFIXES = \[(.*?)\]/s', $js, $m);
        preg_match_all("/'([^']+)'/", $m[1], $names);
        $this->assertEqualsCanonicalizing(\App\Support\PublicTokenScrubber::PUBLIC_PREFIXES, $names[1]);
    }

    public function test_event_message_with_client_data_is_redacted(): void
    {
        $event = Event::createEvent();
        $event->setMessage('Falhou para cliente.teste@invalid.example com NIF 123456789');

        $sent = MidaErrorReporter::boundedEvent($event);

        $this->assertStringNotContainsString('invalid.example', (string) $sent->getMessage());
        $this->assertStringNotContainsString('123456789', (string) $sent->getMessage());
    }
}
