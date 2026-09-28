<?php

namespace App\Notifications;

class RealEstateRgpdSignedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return !empty($this->data['rejected'])
            ? 'Imobiliário: o proprietário recusou o RGPD — Processo ' . ($this->data['process_number'] ?? '')
            : 'Imobiliário: RGPD assinado pelo proprietário — Processo ' . ($this->data['process_number'] ?? '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-rgpd-signed';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_rgpd_signed';
    }
}
