<?php

namespace App\Notifications;

class FundingBankSelectedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $bank = $this->data['bank_name'] ?? 'banco';
        $number = $this->data['proposal_number'] ?? '';
        return trim("Cliente escolheu o banco {$bank} — Processo {$number}");
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-bank-selected';
    }

    protected function getTypeKey(): string
    {
        return 'funding_bank_selected';
    }
}
