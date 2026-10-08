<?php

namespace App\Mail;

use App\Mail\Transport\CircuitBreakerTransport;
use Illuminate\Mail\MailManager;

/**
 * LF-100506 — o MailManager do Laravel com o disjuntor do servidor de email
 * (App\Support\MailCircuitBreaker) à volta do transporte de cada mailer
 * configurado em config/mail.php. Fica de fora:
 *  - `array` e `log`: não ligam a nada (testes, DEV com log);
 *  - Mail::build(): o SMTP próprio de cada gestora (LF-100372) é outro
 *    servidor, com a sua própria recusa e o seu próprio aviso.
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
}
