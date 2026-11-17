<?php

namespace App\Mail\Transport;

use App\Support\MailCircuitBreaker;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * LF-100506 — o envio não foi tentado: o disjuntor está armado. É uma
 * TransportException para quem já apanha as falhas de transporte (LF-1133,
 * GcSenderFallback) a tratar como as outras; a mensagem é o motivo que fica
 * no histórico do processo.
 */
final class MailServerUnavailable extends TransportException
{
    public function __construct(public readonly ?string $downUntil = null, ?string $reason = null)
    {
        parent::__construct($reason ?? MailCircuitBreaker::REASON);
    }
}
