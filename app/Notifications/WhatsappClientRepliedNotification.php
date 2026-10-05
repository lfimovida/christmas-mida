<?php

namespace App\Notifications;

/**
 * A client wrote on WhatsApp (LF-152).
 *
 * The class name is the StudlyCase of the type key, which is how
 * EmailNotificationService resolves it — `whatsapp_client_replied` gives
 * `WhatsappClientReplied`, with a lowercase "app". Renaming it to the prettier
 * `WhatsAppClientRepliedNotification` breaks the lookup silently: the service
 * logs a missing class and nobody is notified.
 *
 * LF-1462: this class is the EMAIL only. The bell is written by
 * WhatsAppInboundAlertService, because it has to be grouped (one entry per
 * process and recipient within a few minutes) and must never carry what the
 * client wrote — while the email keeps its text, byte for byte. A single
 * `database` channel through notify() can do neither, so via() is mail-only and
 * toArray() is the bell-safe shape the service stores.
 */
class WhatsappClientRepliedNotification extends BaseNotification
{
    public function via($notifiable): array
    {
        return $this->blockedByRgpdWithdrawal() ? [] : ['mail'];
    }

    /**
     * What the bell stores: the process, the deadline and a counter. Never the
     * client's text, filename or name (LF-1462). `data.proposal_id` is also
     * what the RGPD withdrawal sweeps notifications by.
     */
    public function toArray($notifiable): array
    {
        $ref = $this->data['proposal_number'] ?? ('#' . ($this->data['proposal_id'] ?? ''));

        return [
            'type' => $this->getTypeKey(),
            'title' => "Nova mensagem de WhatsApp — processo nº {$ref}",
            'data' => [
                'proposal_id'     => $this->data['proposal_id'] ?? null,
                'proposal_number' => $this->data['proposal_number'] ?? null,
                'reply_until'     => $this->data['reply_until'] ?? null,
                'count'           => 1,
            ],
            'related_model_type' => $this->relatedModel ? get_class($this->relatedModel) : null,
            'related_model_id' => $this->relatedModel ? $this->relatedModel->id : null,
        ];
    }

    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);

        return $ref
            ? "O cliente respondeu por WhatsApp no processo {$ref}"
            : 'O cliente respondeu por WhatsApp';
    }

    protected function getView(): string
    {
        return 'emails.notifications.whatsapp-client-replied';
    }

    protected function getTypeKey(): string
    {
        return 'whatsapp_client_replied';
    }
}
