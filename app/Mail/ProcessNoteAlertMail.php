<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Alerta por email de uma nova nota do processo, enviado ao destinatário
 * escolhido (consultor ou cliente) quando o canal "Email" é selecionado nas
 * "Notas sobre o processo".
 */
class ProcessNoteAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $noteText,
        public string $processNumber,
        public ?string $recipientName = null,
        public ?string $authorLabel = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Nova nota no seu processo de crédito {$this->processNumber}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.process-note-alert',
            with: [
                'noteText' => $this->noteText,
                'processNumber' => $this->processNumber,
                'recipientName' => $this->recipientName,
                'authorLabel' => $this->authorLabel,
            ],
        );
    }
}
