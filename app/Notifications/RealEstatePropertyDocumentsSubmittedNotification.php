<?php

namespace App\Notifications;

class RealEstatePropertyDocumentsSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Imobiliário: o proprietário enviou documentos — Processo ' . ($this->data['process_number'] ?? '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-property-documents-submitted';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_property_documents_submitted';
    }
}
