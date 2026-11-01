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
        // Remetente da cópia do CLIENTE: passar SEMPRE
        // Proposal::clientCreditSender() (a GC atribuída ou, sem ela, os
        // financiamentos). null cai em mail.credit_from — um chamador que se
        // esqueça dele manda o email dos financiamentos e não da GC.
        public ?array $clientSender = null,
        // LF-252: o link de retirada do RGPD — só na cópia do CLIENTE.
        public ?string $rgpdWithdrawUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        $subject = $this->audience === 'internal'
            ? "Relatório do processo de crédito {$this->processNumber} enviado ao cliente"
            : "Relatório do seu processo de crédito {$this->processNumber}";

        $forClient = $this->audience === 'client';

        return new Envelope(
            subject: $subject,
            from: $forClient ? self::clientFrom($this->clientSender) : null,
            replyTo: $forClient ? self::clientReplyTo($this->clientSender, $this->footerContact) : [],
        );
    }

    /**
     * From de um email de CLIENTE do processo de crédito: a GC atribuída
     * (decisão do André de 30/09, como os emails aos bancos) ou, sem GC, o
     * endereço dos financiamentos (LF-308, config mail.credit_from). As cópias
     * internas (consultor/superior/CEO) mantêm o remetente default.
     *
     * @param array{address: string, name: ?string, is_gc?: bool}|null $sender
     */
    public static function clientFrom(?array $sender): ?Address
    {
        $sender ??= \App\Models\Proposal::creditFromFallback();

        return $sender ? new Address($sender['address'], $sender['name'] ?? null) : null;
    }

    /**
     * Reply-To de um email de CLIENTE: a GC que o assina; sem GC, o contacto
     * que o rodapé mostra (LF-100134). Sem isto o "Responder" ia para a caixa
     * partilhada dos financiamentos enquanto o rodapé mandava escrever à GC.
     *
     * @return array<int, Address>
     */
    public static function clientReplyTo(?array $sender, ?array $footerContact): array
    {
        // rejected_gc: recurso depois de o relay recusar a GC (GcSenderFallback)
        // — responder para a mailbox dela devolvia o email.
        if (!empty($sender['is_gc']) || !empty($sender['rejected_gc'])) {
            return [new Address($sender['address'], $sender['name'] ?? null)];
        }

        $replyTo = $footerContact['email'] ?? null;

        return $replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL) ? [new Address($replyTo)] : [];
    }

    /**
     * Rodapé de um email de CLIENTE: o contacto da GC (LF-100134), excepto
     * quando o relay recusou a mailbox dela e o email seguiu do recurso
     * (GcSenderFallback, rejected_gc) — aí o email mostrado é o endereço que
     * de facto enviou, não a mailbox que acabou de ser recusada.
     *
     * @return array{phone: string, email: string}|null
     */
    public static function clientFooterContact(?array $footerContact, ?array $sender): ?array
    {
        if ($footerContact !== null && !empty($sender['rejected_gc'])) {
            $footerContact['email'] = $sender['address'];
        }

        return $footerContact;
    }

    public function content(): Content
    {
        // Na PROPRIEDADE e não só no with(): as propriedades públicas entram
        // na view por cima do with() (Mailable::buildViewData).
        $this->footerContact = self::clientFooterContact($this->footerContact, $this->clientSender);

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
                // Not the property name: public properties override with() in the view.
                'clientRgpdWithdrawUrl' => $this->audience === 'client' ? $this->rgpdWithdrawUrl : null,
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
