<?php

namespace App\Notifications;

class PolicyPaymentAtRiskNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $number = $this->data['policy_number'] ?? '';
        return "Apólice em risco de cancelamento — {$number}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.policy-payment-at-risk';
    }

    protected function getTypeKey(): string
    {
        return 'policy_payment_at_risk';
    }
}
