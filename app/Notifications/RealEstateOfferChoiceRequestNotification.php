<?php

namespace App\Notifications;

class RealEstateOfferChoiceRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Propostas para o teu imóvel — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-offer-choice-request';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_offer_choice_request';
    }
}
