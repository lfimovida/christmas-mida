<?php

namespace App\Mail;

use App\Mail\Transport\CircuitBreakerTransport;
use App\Mail\Transport\LoginGuardTransport;
use App\Support\SmtpAuthMode;
use Illuminate\Mail\MailManager;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/**
 * LF-100506 — o MailManager do Laravel com o disjuntor do servidor de email
 * (App\Support\MailCircuitBreaker) à volta do transporte de cada mailer
 * configurado em config/mail.php. Fica de fora:
 *  - `array` e `log`: não ligam a nada (testes, DEV com log);
 *  - Mail::build(): o SMTP próprio de cada gestora (LF-100372) é outro
 *    servidor, com a sua própria recusa e o seu próprio aviso.
 *
 * LF-100519 — every SMTP transport built here (configured mailers AND the
 * managers' own SMTP via Mail::build) authenticates with a single method
 * (SmtpAuthMode), so a refused password costs one failed login per send, and
 * sits inside LoginGuardTransport: the global cap on failed logins per host
 * (MailLoginGuard), shared with the IMAP reads; per account (host + username)
 * and per host (LF-100521).
 */
class BreakerMailManager extends MailManager
{
    /** Transportes que não ligam a um servidor. */
    private const LOCAL_TRANSPORTS = ['array', 'log'];

    protected function resolve($name)
    {
        $mailer = parent::resolve($name);

        $transport = $this->getConfig($name)['transport'] ?? $this->app['config']['mail.driver'];
        if (! in_array($transport, self::LOCAL_TRANSPORTS, true)) {
            $mailer->setSymfonyTransport(new CircuitBreakerTransport($mailer->getSymfonyTransport(), (string) $name));
        }

        return $mailer;
    }

    protected function createSmtpTransport(array $config)
    {
        $transport = parent::createSmtpTransport($config);
        // 'smtp:mailbox' is the managers' own SMTP (ProcessEmailSender::smtpConfig).
        return new LoginGuardTransport(
            $transport,
            (string) ($config['host'] ?? ''),
            'smtp:' . ($config['name'] ?? 'default'),
            (string) ($config['username'] ?? ''),
        );
    }

    protected function configureSmtpTransport(EsmtpTransport $transport, array $config)
    {
        $transport = parent::configureSmtpTransport($transport, $config);

        return SmtpAuthMode::apply($transport, $config['auth_mode'] ?? $this->app['config']['mail.mailers.smtp.auth_mode']);
    }
}
