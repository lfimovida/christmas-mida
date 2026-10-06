<?php

namespace App\Notifications;

/**
 * LF-100170 — o formando devolveu o contrato assinado + BI/CC; a Academia tem
 * uma assinatura para validar.
 */
class AcademyContractReceivedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $traineeName = $this->data['trainee_name'] ?? 'Um formando';
        return "Contrato assinado recebido: {$traineeName}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.academy-contract-received';
    }

    protected function getTypeKey(): string
    {
        return 'academy_contract_received';
    }
}
