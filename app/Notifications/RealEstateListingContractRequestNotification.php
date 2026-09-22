<?php

namespace App\Notifications;

class RealEstateListingContractRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Contrato de angariação — Processo de Imobiliário Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-listing-contract-request';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_listing_contract_request';
    }
}
