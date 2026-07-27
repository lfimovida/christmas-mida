<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The report the Gestora de Crédito writes and sends to the client for a credit
 * process. Free-text body, sent synchronously. Part of Gestão dos Bancos
 * Mutuantes — Fase 3.
 */
class ClientReportMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $bodyText,
        public string $processNumber,
        public ?string $clientName = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Relatório do seu processo de crédito {$this->processNumber}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.client-report',
            with: [
                'bodyText' => $this->bodyText,
                'processNumber' => $this->processNumber,
                'clientName' => $this->clientName,
            ],
        );
    }
}
