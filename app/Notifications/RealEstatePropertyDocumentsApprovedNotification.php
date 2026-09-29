<?php

namespace App\Notifications;

/** LF-100383 — the owner's property documents were concluded and approved. */
class RealEstatePropertyDocumentsApprovedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Documentos do imóvel aprovados — Processo de Imobiliário Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-property-documents-approved';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_property_documents_approved';
    }
}
