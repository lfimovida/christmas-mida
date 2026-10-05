<?php

namespace App\Notifications;

class RealEstateCpcvSignatureRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'CPCV assinado — Processo de Imobiliário Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.real-estate-cpcv-signature-request';
    }

    protected function getTypeKey(): string
    {
        return 'real_estate_cpcv_signature_request';
    }
}
