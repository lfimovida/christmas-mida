<?php

namespace App\Mail;

use App\Mail\Concerns\SetsOutgoingMessageId;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * «Enviar email ao cliente» (LF-1459): o texto que a equipa escreveu, os
 * anexos e o botão «Responder com o documento assinado».
 *
 * Remetente e Reply-To são os dos outros emails de CLIENTE do crédito
 * (ClientReportMail::clientFrom/clientReplyTo): a Gestora atribuída ou, sem
 * ela, os financiamentos — com o recurso do GcSenderFallback quando o relay
 * recusa a mailbox da GC. O Message-ID é nosso (SetsOutgoingMessageId) e fica
 * no registo, para a resposta do cliente por email voltar ao processo.
 *
 * Um email POR titular, cada um com o seu link de resposta; a cópia ao
 * consultor é um email à parte ($copyFor = a quem foi o original), SEM link —
 * quem responde pelo link é o cliente (revisão B do #529).
 */
class ProcessClientEmailMail extends Mailable
{
    use Queueable, SerializesModels, SetsOutgoingMessageId;

    /**
     * @param array<int, array{email: string, name: ?string}> $toRecipients
     * @param array<int, array{email: string, name: ?string}> $ccRecipients
     * @param array<int, array{name: string, mime: string, contents: string}> $files
     */
    public function __construct(
        public string $subjectLine,
        public string $bodyText,
        public string $processNumber,
        public array $toRecipients,
        public array $ccRecipients = [],
        public array $files = [],
        public ?string $replyUrl = null,
        public ?string $replyDeadline = null,
        public ?array $footerContact = null,
        public ?array $clientSender = null,
        public ?string $outgoingMessageId = null,
        // Cópia ao consultor: os nomes a quem o original foi; null = é o original.
        public ?string $copyFor = null,
        // LF-252: the titular's own withdrawal link; null for banks and copies.
        public ?string $rgpdWithdrawUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->copyFor ? 'Cópia: ' . $this->subjectLine : $this->subjectLine,
            from: ClientReportMail::clientFrom($this->clientSender),
            to: array_map(fn ($r) => new Address($r['email'], $r['name'] ?? null), $this->toRecipients),
            cc: array_map(fn ($r) => new Address($r['email'], $r['name'] ?? null), $this->ccRecipients),
            replyTo: ClientReportMail::clientReplyTo($this->clientSender, $this->footerContact),
        );
    }

    public function content(): Content
    {
        $this->footerContact = ClientReportMail::clientFooterContact($this->footerContact, $this->clientSender);

        $names = array_values(array_filter(array_map(fn ($r) => $r['name'] ?? null, $this->toRecipients)));

        return new Content(
            view: 'emails.process-client-email',
            with: [
                'bodyText' => $this->bodyText,
                'processNumber' => $this->processNumber,
                'greetingNames' => $this->copyFor ? [] : $names,
                'copyFor' => $this->copyFor,
                'replyUrl' => $this->replyUrl,
                'replyDeadline' => $this->replyDeadline,
                'fileNames' => array_map(fn ($f) => $f['name'], $this->files),
                'footerContact' => $this->footerContact,
                // Not the property name: public properties override with() in the view.
                'clientRgpdWithdrawUrl' => $this->copyFor ? null : $this->rgpdWithdrawUrl,
            ],
        );
    }

    public function attachments(): array
    {
        return array_map(
            fn ($f) => Attachment::fromData(fn () => $f['contents'], $f['name'])->withMime($f['mime']),
            $this->files
        );
    }
}
