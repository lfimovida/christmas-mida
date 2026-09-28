<?php

namespace App\Notifications;

class RealEstateOfferReceivedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Imobiliário: proposta de compra recebida — Processo ' . ($this->data['process_number'] ?? '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-offer-received';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_offer_received';
    }
}
