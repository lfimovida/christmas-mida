<?php

namespace App\Notifications;

class FundingStageChangedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $stage = $this->data['new_stage'] ?? 'alterado';
        return "Estado do Financiamento: {$stage}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-stage-changed';
    }

    protected function getTypeKey(): string
    {
        return 'funding_stage_changed';
    }
}





