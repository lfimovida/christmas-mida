<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * O relatório que a Gestora de Crédito escreve e envia para um processo de
 * crédito. Vai em emails individuais: o cliente (1º titular) recebe o relatório
 * do "seu" processo; o consultor / superior / CEO recebem o MESMO relatório mas
 * com a saudação adaptada (é uma cópia do que foi enviado ao cliente). O que
 * distingue o texto é o par $recipientName + $audience.
 */
class ClientReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array<int, array{path: string, name?: string, mime?: string}> $attachmentFiles
     * @param string $audience 'client' (o titular) ou 'internal' (consultor/superior/CEO)
     * @param array{phone: string, email: string}|null $footerContact Contactos da GC
     *        atribuída (LF-100134) — só na cópia do CLIENTE; null = contactos da empresa.
     */
    public function __construct(
        public string $bodyText,
        public string $processNumber,
        public ?string $clientName = null,
        public array $attachmentFiles = [],
        public ?string $recipientName = null,
        public string $audience = 'client',
        public ?string $choiceUrl = null,
        public ?array $footerContact = null,
        // LF-1099: o PDF da simulação do Seguro de Vida segue anexado? A caixa
        // "Em anexo" do email só o menciona quando é verdade.
        public bool $withInsurancePdf = false,
    ) {}

    public function envelope(): Envelope
    {
        $subject = $this->audience === 'internal'
            ? "Relatório do processo de crédito {$this->processNumber} enviado ao cliente"
            : "Relatório do seu processo de crédito {$this->processNumber}";

        // LF-308: a cópia do CLIENTE sai do endereço dos financiamentos; as
        // cópias internas (consultor/superior/CEO) mantêm o remetente default.
        $creditFrom = config('mail.credit_from');
        $forClient = $this->audience === 'client';

        // Reply-To = o contacto que ESTE email mostra no rodapé (a GC
        // atribuída, LF-100134). Sem ele, "Responder" ia para a caixa
        // partilhada dos financiamentos enquanto o rodapé mandava o cliente
        // escrever à GC.
        $replyTo = $forClient ? ($this->footerContact['email'] ?? null) : null;

        return new Envelope(
            subject: $subject,
            from: $forClient && !empty($creditFrom['address'])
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
            view: 'emails.client-report',
            with: [
                'bodyText' => $this->bodyText,
                'processNumber' => $this->processNumber,
                'clientName' => $this->clientName,
                'recipientName' => $this->recipientName,
                'audience' => $this->audience,
                'choiceUrl' => $this->choiceUrl,
                'footerContact' => $this->footerContact,
                'withInsurancePdf' => $this->withInsurancePdf,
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
