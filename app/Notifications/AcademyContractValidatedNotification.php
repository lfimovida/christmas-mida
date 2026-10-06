<?php

namespace App\Notifications;

/**
 * LF-100170 — assinatura validada contra o BI/CC: o formando passou a ter
 * acesso à plataforma com o novo cargo.
 */
class AcademyContractValidatedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Contrato validado — bem-vindo(a) à L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.academy-contract-validated';
    }

    protected function getTypeKey(): string
    {
        return 'academy_contract_validated';
    }
}
