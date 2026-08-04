<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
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

    /**
     * @param array<int, array{path: string, name?: string, mime?: string}> $attachmentFiles
     */
    public function __construct(
        public string $bodyText,
        public string $processNumber,
        public ?string $clientName = null,
        public array $attachmentFiles = [],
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

    /**
     * Anexos: PDF do mapa de simulações + FINES submetidas (passados como
     * ['path' => ..., 'name' => ..., 'mime' => ...]).
     */
    public function attachments(): array
    {
        return collect($this->attachmentFiles)
            ->filter(fn ($a) => !empty($a['path']) && is_file($a['path']))
            ->map(fn ($a) => Attachment::fromPath($a['path'])
                ->as($a['name'] ?? basename($a['path']))
                ->withMime($a['mime'] ?? 'application/pdf'))
            ->values()
            ->all();
    }
}
