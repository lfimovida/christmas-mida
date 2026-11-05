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

    public function test_event_message_with_client_data_is_redacted(): void
    {
        $event = Event::createEvent();
        $event->setMessage('Falhou para cliente.teste@invalid.example com NIF 123456789');

        $sent = MidaErrorReporter::boundedEvent($event);

        $this->assertStringNotContainsString('invalid.example', (string) $sent->getMessage());
        $this->assertStringNotContainsString('123456789', (string) $sent->getMessage());
    }
}
