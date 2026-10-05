<?php

namespace App\Mail;

use App\Mail\Concerns\SetsOutgoingMessageId;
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
    use Queueable, SerializesModels, SetsOutgoingMessageId;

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
        // perna sai em nome da GC (ou dos financiamentos, sem GC);
        // internos/parceiro mantêm o remetente default.
        public bool $forClient = false,
        // Remetente da perna do CLIENTE: passar SEMPRE
        // Proposal::clientCreditSender() (ver ClientReportMail).
        public ?array $clientSender = null,
        // LF-100448: our own Message-ID, also recorded on the email log, so a
        // client's reply (it lands in the GC's mailbox) comes back to the
        // process through ProcessEmailMatcher.
        public ?string $outgoingMessageId = null,
    ) {}

    public function envelope(): Envelope
    {
        // Mesmas regras de From/Reply-To do relatório ao cliente.
        return new Envelope(
            subject: "Nova nota no seu processo de crédito {$this->processNumber}",
            from: $this->forClient ? ClientReportMail::clientFrom($this->clientSender) : null,
            replyTo: $this->forClient ? ClientReportMail::clientReplyTo($this->clientSender, $this->footerContact) : [],
        );
    }

    public function content(): Content
    {
        // Na PROPRIEDADE e não só no with(): as propriedades públicas entram
        // na view por cima do with() (Mailable::buildViewData).
        $this->footerContact = ClientReportMail::clientFooterContact($this->footerContact, $this->clientSender);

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
