<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email sent by the Gestora de Crédito to a bank with the process documents
 * attached (ZIP) and her personalised note. Sent synchronously — the ZIP is a
 * temp file that is cleaned up right after the send.
 */
class ProcessDocumentsToBanksMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $bankName,
        public string $noteText,
        public string $processNumber,
        public ?string $clientName = null,
        public ?string $zipPath = null,
        public ?string $zipName = null,
        public bool $isReminder = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->isReminder
                ? "Lembrete: Processo de crédito {$this->processNumber} — pedido de simulação"
                : "Processo de crédito {$this->processNumber} — Documentação",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.process-documents-to-banks',
            with: [
                'bankName'       => $this->bankName,
                'noteText'       => $this->noteText,
                'processNumber'  => $this->processNumber,
                'clientName'     => $this->clientName,
                'hasAttachment'  => (bool) ($this->zipPath && is_file($this->zipPath)),
            ],
        );
    }

    public function attachments(): array
    {
        if ($this->zipPath && is_file($this->zipPath)) {
            return [
                Attachment::fromPath($this->zipPath)
                    ->as($this->zipName ?: 'documentos.zip')
                    ->withMime('application/zip'),
            ];
        }
        return [];
    }
}
