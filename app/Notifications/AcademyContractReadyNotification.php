<?php

namespace App\Notifications;

/**
 * LF-100170 — o formando concluiu a Academia com aproveitamento: a minuta do
 * contrato de consultor está pronta para assinar.
 */
class AcademyContractReadyNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'O seu contrato de consultor está pronto para assinar';
    }

    protected function getView(): string
    {
        return 'emails.notifications.academy-contract-ready';
    }

    protected function getTypeKey(): string
    {
        return 'academy_contract_ready';
    }
}
