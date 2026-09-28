<?php

namespace App\Notifications;

/**
 * Double opt-in confirmation sent to the address that a marketing consent was
 * recorded for. Until the recipient clicks the link inside, the consent stays
 * pending and does not count towards any send. Gated through Email Settings via
 * the 'marketing_consent_confirmation' type.
 */
class MarketingConsentConfirmationNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Confirme a subscrição de comunicações de marketing - LF Seguros';
    }

    protected function getView(): string
    {
        return 'emails.notifications.marketing-consent-confirmation';
    }

    protected function getTypeKey(): string
    {
        return 'marketing_consent_confirmation';
    }
}
