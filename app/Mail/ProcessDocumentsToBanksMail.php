<?php

namespace App\Mail;

use App\Mail\Concerns\SetsOutgoingMessageId;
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
 *
 * $asksForSimulations marks the email that carries the documentation for the
 * first time: it is the one that has to state what the bank is expected to do
 * with them (L&F, 19/08 — "é importante que o primeiro email com a
 * documentação refira que é para eles enviarem as simulações"). Reminders and
 * later top-up sends leave the request out; by then it has been asked.
 *
 * $extraAttachments carries the files the GC picked in the compose box: the
 * process documents she chose travel in the ZIP, ad-hoc uploads travel here.
 * Each entry is ['path' => absolute path, 'name' => filename, 'mime' => type].
 *
 * $internalCopy marks the copy that Admin → Definições de Email sends to the
 * L&F's own people (LF-100188). It carries no attachments (André, 23/10): the
 * documents went to the bank and live in the process, and a copy per person
 * would multiply the client's documents across mailboxes. The body says so
 * instead of the "Em anexo" box. The bank's own email is unchanged.
 */
class ProcessDocumentsToBanksMail extends Mailable
{
    use Queueable, SerializesModels, SetsOutgoingMessageId;

    public function __construct(
        public string $bankName,
        public string $noteText,
        public string $processNumber,
        public ?string $clientName = null,
        public ?string $zipPath = null,
        public ?string $zipName = null,
        public bool $isReminder = false,
        public bool $asksForSimulations = false,
        public array $extraAttachments = [],
        public ?string $subjectOverride = null,
        // Set by the sender so the id is known before the transport invents
        // one — it is what a bank's reply quotes in In-Reply-To, and the
        // column that stores it cannot be backfilled (LF-100095).
        public ?string $outgoingMessageId = null,
        public bool $keepSubjectNotice = false,
        public bool $internalCopy = false,
        // LF-1755: L&F's own number at this bank (null = no line in the body).
        public ?string $bankInternalNumber = null,
    ) {}

    /** The same email, as the internal copy: same text, no attachments. */
    public function asInternalCopy(): static
    {
        $this->internalCopy = true;
        // Both address the bank (send us the simulation, reply without touching
        // the subject); on the copy they told the team to answer as the bank.
        // Set here, not in content(): public properties override its `with`.
        $this->asksForSimulations = false;
        $this->keepSubjectNotice = false;

        return $this;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectOverride ?: ($this->isReminder
                ? "Lembrete: Processo de crédito {$this->processNumber} — pedido de simulação"
                : "Processo de crédito {$this->processNumber} — Documentação"),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.process-documents-to-banks',
            with: [
                'bankName'           => $this->bankName,
                'bankInternalNumber' => trim((string) $this->bankInternalNumber) ?: null,
                'noteText'           => $this->noteText,
                'processNumber'      => $this->processNumber,
                'clientName'         => $this->clientName,
                'hasAttachment'      => !$this->internalCopy && $this->bankGetsAttachments(),
                'internalCopy'       => $this->internalCopy,
                // A reminder only exists because documents went before; a
                // note sent with no files must not claim any went.
                'documentsWentToBank' => $this->internalCopy
                    && ($this->isReminder || $this->bankGetsAttachments()),
                'asksForSimulations' => $this->asksForSimulations,
                // The notice the L&F wrote for LF-1095, asking the bank manager
                // to reply without touching the subject. It goes at the top of
                // the body rather than in the subject line itself: the subject
                // has to stay short enough to survive, and the text is a
                // paragraph. Confirmation of that placement is still owed by
                // the Margarida — see the card.
                'keepSubjectNotice'  => $this->keepSubjectNotice,
            ],
        );
    }

    public function attachments(): array
    {
        if ($this->internalCopy) {
            return [];
        }

        $attachments = [];

        if ($this->zipPath && is_file($this->zipPath)) {
            $attachments[] = Attachment::fromPath($this->zipPath)
                ->as($this->zipName ?: 'documentos.zip')
                ->withMime('application/zip');
        }

        foreach ($this->attachmentFiles() as $file) {
            $attachment = Attachment::fromPath($file['path'])
                ->as($file['name'] ?: basename($file['path']));
            if (!empty($file['mime'])) {
                $attachment->withMime($file['mime']);
            }
            $attachments[] = $attachment;
        }

        return $attachments;
    }

    private function bankGetsAttachments(): bool
    {
        return ($this->zipPath && is_file($this->zipPath)) || !empty($this->attachmentFiles());
    }

    /** @return array<int, array{path: string, name: ?string, mime: ?string}> */
    private function attachmentFiles(): array
    {
        return array_values(array_filter(
            $this->extraAttachments,
            fn ($f) => !empty($f['path']) && is_file($f['path'])
        ));
    }
}
