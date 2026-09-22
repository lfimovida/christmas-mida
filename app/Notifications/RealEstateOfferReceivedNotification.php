<?php

namespace App\Notifications;

class RealEstateOfferReceivedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Proposta de compra recebida — Processo de Imobiliário Grupo L&F';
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
