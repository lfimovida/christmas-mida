<?php

namespace App\Notifications;

use App\Models\SupportTicket;
use Illuminate\Notifications\Notification;

/**
 * LF-100391 — o aviso no sino de um ticket: novo ticket (a quem gere), nova
 * resposta, mudança de estado. Só canal database e sempre: o email é outro
 * tipo, gerido em Definições de Email e desligado por omissão.
 *
 * Os dados guardam a referência e o estado, nunca o título nem a descrição:
 * o texto do ticket pode falar de um cliente, e esta linha vive na tabela
 * `notifications` do destinatário, longe do ticket.
 */
class SupportTicketSiteAlertNotification extends Notification
{
    public const CREATED = 'support_ticket_created';

    public const REPLY = 'support_ticket_reply';

    public const STATUS = 'support_ticket_status';

    public const ESCALATED = 'support_ticket_escalated';

    /** LF-100391 Slice 2 (PR-4): a Mida answer still waiting for the author, 120 h on. */
    public const REMINDER = 'support_ticket_reminder';

    public function __construct(
        public string $event,
        public int $ticketId,
        public string $reference,
        public string $statusLabel,
        public ?string $dedupeKey = null,
    ) {}

    public static function for(string $event, SupportTicket $ticket, ?string $dedupeKey = null): self
    {
        $notification = new self($event, $ticket->id, $ticket->reference(), $ticket->statusLabel(), $dedupeKey);
        if ($dedupeKey !== null) {
            $hash = hash('sha256', $dedupeKey.':'.$ticket->id.':'.$event);
            $notification->id = substr($hash, 0, 8).'-'.substr($hash, 8, 4).'-4'.substr($hash, 13, 3)
                .'-'.dechex((hexdec(substr($hash, 16, 2)) & 0x3F) | 0x80).substr($hash, 18, 2)
                .'-'.substr($hash, 20, 12);
        }

        return $notification;
    }

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return [
            'type' => $this->event,
            'title' => match ($this->event) {
                self::CREATED => "Novo ticket {$this->reference}",
                self::REPLY => "Nova resposta no ticket {$this->reference}",
                self::ESCALATED => "Ticket {$this->reference} requer suporte humano",
                self::REMINDER => "Ticket {$this->reference}: a MIDA respondeu à sua dúvida. Confirme se a resposta resolveu a situação.",
                default => "Ticket {$this->reference}: {$this->statusLabel}",
            },
            'data' => [
                'ticket_id' => $this->ticketId,
                'reference' => $this->reference,
                'status_label' => $this->statusLabel,
            ],
            'related_model_type' => SupportTicket::class,
            'related_model_id' => $this->ticketId,
        ];
    }
}
