<?php

namespace App\Notifications;

/**
 * LF-100243 — a lead registered from a real-estate campaign lands on the
 * consultant responsible for the process. When someone else registered it,
 * the consultant is told in the bell, the way the #386 lead modal does.
 *
 * Bell only: no email type exists for this, so `via()` never sends mail and
 * `getView()` is never rendered.
 */
class RealEstateCampaignLeadNotification extends BaseNotification
{
    public function via($notifiable): array
    {
        return ['database'];
    }

    protected function getSubject(): string
    {
        return 'Imobiliário: nova lead da campanha «' . ($this->data['campaign_name'] ?? '') . '»';
    }

    protected function getView(): string
    {
        return 'emails.notifications.lead-wants-contact';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_campaign_lead';
    }
}
