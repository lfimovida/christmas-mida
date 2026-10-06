<?php

namespace App\Notifications;

/**
 * LF-100170 — a entrega (contrato assinado + BI/CC) foi rejeitada com motivo;
 * o formando pode voltar a submeter.
 */
class AcademyContractRejectedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Contrato de consultor — entrega rejeitada';
    }

    protected function getView(): string
    {
        return 'emails.notifications.academy-contract-rejected';
    }

    protected function getTypeKey(): string
    {
        return 'academy_contract_rejected';
    }
}
