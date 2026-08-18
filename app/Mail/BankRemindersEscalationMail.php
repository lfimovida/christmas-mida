<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Escalation emails of the daily bank reminders (LF-118), sent to the credit
 * manager of the process:
 *
 *  - mode 'check' (day 5): the reminders keep going out with no bank marked as
 *    responded — asks her to check the inbox and mark any replies, so a bank
 *    that already answered stops being spammed.
 *  - mode 'stopped' (day 10): the daily reminder switched itself off; she can
 *    re-enable it in the box if the silence is real.
 */
class BankRemindersEscalationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $mode, // 'check' | 'stopped'
        public string $processNumber,
        public int $processId,
        public array $outstandingBanks,
        public int $daysSent,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->mode === 'stopped'
                ? "Lembretes aos bancos suspensos — Processo {$this->processNumber}"
                : "Algum banco já respondeu? — Processo {$this->processNumber}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.bank-reminders-escalation',
            with: [
                'mode'             => $this->mode,
                'processNumber'    => $this->processNumber,
                'processId'        => $this->processId,
                'outstandingBanks' => $this->outstandingBanks,
                'daysSent'         => $this->daysSent,
            ],
        );
    }
}
