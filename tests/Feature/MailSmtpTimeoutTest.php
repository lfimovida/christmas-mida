<?php

namespace Tests\Feature;

use App\Services\ProcessEmail\ProcessEmailSender;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * HOTFIX 10.2 / LF-100506 (parte 1) — um servidor de email que não responde
 * não pode prender o pedido (nem o scheduler) até ao timeout TCP do sistema.
 *
 * O Symfony usa `timeout` como limite da ligação E de cada leitura do socket;
 * com 5 s uma ligação a um endereço que descarta pacotes falha em ~5 s, dentro
 * do orçamento de 10 s.
 */
class MailSmtpTimeoutTest extends TestCase
{
    /** Endereço não encaminhável (RFC 5737 não serve: este descarta SYN em vez de recusar). */
    private const BLACKHOLE = '10.255.255.1';

    private function streamTimeout(object $transport): float
    {
        // Em main o mailer smtp vem embrulhado pelo disjuntor (LF-100506) e
        // pela guarda de logins (LF-100519); o socket vive no transporte interior.
        while ($transport instanceof \App\Mail\Transport\CircuitBreakerTransport
            || $transport instanceof \App\Mail\Transport\LoginGuardTransport) {
            $transport = $transport->inner();
        }
        $stream = $transport->getStream();
        $property = new \ReflectionProperty($stream, 'timeout');
        $property->setAccessible(true);

        return (float) $property->getValue($stream);
    }

    public function test_the_default_smtp_mailer_has_a_short_timeout(): void
    {
        $timeout = (int) config('mail.mailers.smtp.timeout');

        $this->assertGreaterThan(0, $timeout, 'sem timeout o Symfony espera o do sistema (dezenas de segundos)');
        $this->assertLessThanOrEqual(15, $timeout, 'ligação ≤ 15 s (anexos grandes: ver config/mail.php)');
    }

    public function test_a_zero_timeout_never_means_fail_at_once(): void
    {
        putenv('MAIL_TIMEOUT=0');
        $_ENV['MAIL_TIMEOUT'] = $_SERVER['MAIL_TIMEOUT'] = '0';
        try {
            $mail = require base_path('config/mail.php');
        } finally {
            putenv('MAIL_TIMEOUT');
            unset($_ENV['MAIL_TIMEOUT'], $_SERVER['MAIL_TIMEOUT']);
        }

        $this->assertSame(1, $mail['mailers']['smtp']['timeout']);
    }

    public function test_the_timeout_reaches_the_symfony_socket(): void
    {
        config(['mail.mailers.smtp.host' => self::BLACKHOLE, 'mail.mailers.smtp.port' => 25]);
        Mail::purge('smtp');

        $transport = Mail::mailer('smtp')->getSymfonyTransport();

        $this->assertEqualsWithDelta((float) config('mail.mailers.smtp.timeout'), $this->streamTimeout($transport), 0.001);
    }

    public function test_sending_through_an_unreachable_server_fails_within_the_budget(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => self::BLACKHOLE,
            'mail.mailers.smtp.port' => 25,
            'mail.mailers.smtp.encryption' => null,
        ]);
        Mail::purge('smtp');

        $started = microtime(true);
        $failed = false;
        try {
            Mail::mailer('smtp')->raw('corpo', function ($message) {
                $message->to('alguem@example.test')->subject('timeout');
            });
        } catch (\Throwable $e) {
            $failed = true;
        }
        $elapsed = microtime(true) - $started;

        $this->assertTrue($failed, 'o envio para um servidor inalcançável tem de falhar, não passar em silêncio');
        $this->assertLessThanOrEqual(20.0, $elapsed, "o envio demorou {$elapsed}s (orçamento: timeout de 15 s + folga)");
    }

    public function test_the_process_email_smtp_connector_has_its_own_short_timeout(): void
    {
        // O 'timeout' geral (IMAP) continua a 30 s; o do envio é curto e independente.
        config(['process_email.timeout' => 30]);

        $config = ProcessEmailSender::smtpConfig('x@example.test', 'segredo');

        $this->assertGreaterThan(0, $config['timeout']);
        $this->assertLessThanOrEqual(5, $config['timeout']);
    }
}
