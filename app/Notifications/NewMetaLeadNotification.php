<?php

namespace App\Notifications;

/**
 * LF-100054 — aviso interno de que chegou uma lead de um anúncio da Meta
 * (lead ads). Enviado só pelo EmailNotificationService ('new_meta_lead'), ou
 * seja pelas Definições de Email.
 */
class NewMetaLeadNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $name = $this->data['lead_name'] ?? null;
        $title = ! empty($this->data['repeat']) ? 'Lead da Meta Repetida' : 'Nova Lead da Meta';

        return $name ? "{$title} — {$name}" : $title;
    }

    protected function getView(): string
    {
        return 'emails.notifications.new-meta-lead';
    }

    protected function getTypeKey(): string
    {
        return 'new_meta_lead';
    }
}
