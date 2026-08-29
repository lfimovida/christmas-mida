<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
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
        // Preposição contraída correta para preceder o rótulo do autor na frase
        // ("pela" / "pelo" / "por"). Resolvida por papel no controller (LF-332)
        // para o pt-PT ficar correto para todos os papéis, não só a GC.
        public string $authorPreposition = 'por',
        // Contactos da GC atribuída (LF-100134) — só quando o destinatário é o
        // CLIENTE do processo de crédito; null = contactos genéricos da empresa
        // (destinatários internos / parceiro).
        public ?array $footerContact = null,
        // LF-308: true quando o destinatário é o CLIENTE do processo — só essa
        // perna sai do endereço dos financiamentos; internos/parceiro mantêm o
        // remetente default.
        public bool $forClient = false,
    ) {}

    public function envelope(): Envelope
    {
        $creditFrom = config('mail.credit_from');

        // Reply-To = o contacto que ESTE email mostra no rodapé (a GC
        // atribuída, LF-100134); sem ele o "Responder" ia para a caixa
        // partilhada dos financiamentos e não para quem o email indica.
        $replyTo = $this->forClient ? ($this->footerContact['email'] ?? null) : null;

        return new Envelope(
            subject: "Nova nota no seu processo de crédito {$this->processNumber}",
            from: $this->forClient && !empty($creditFrom['address'])
                ? new Address($creditFrom['address'], $creditFrom['name'] ?? null)
                : null,
            replyTo: $replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)
                ? [new Address($replyTo)]
                : [],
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
                'authorPreposition' => $this->authorPreposition,
                'footerContact' => $this->footerContact,
            ],
        );
    }
}
