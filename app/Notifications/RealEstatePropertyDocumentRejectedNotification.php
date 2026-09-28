<?php

namespace App\Notifications;

class RealEstatePropertyDocumentRejectedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Documento do imóvel por rever — Processo de Imobiliário Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-property-document-rejected';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_property_document_rejected';
    }
}
