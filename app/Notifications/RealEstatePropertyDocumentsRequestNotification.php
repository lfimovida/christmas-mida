<?php

namespace App\Notifications;

class RealEstatePropertyDocumentsRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Documentos do imóvel — Processo de Imobiliário Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-property-documents-request';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_property_documents_request';
    }
}
