<?php

namespace App\Notifications;

use Carbon\CarbonImmutable;

class PolicyCreatedClientNotification extends BaseNotification
{
    /**
     * LF-101130 — the insurance start date chosen on the proposal, when it is
     * after today (Lisbon): the policy is issued but cover has not started, so
     * the email must not say «já está ativo». Null when it starts today or
     * earlier, or when no start date was recorded (older proposals).
     */
    public static function laterStart(array $data): ?CarbonImmutable
    {
        if (empty($data['insurance_start_date'])) {
            return null;
        }

        try {
            $start = CarbonImmutable::parse($data['insurance_start_date'], 'Europe/Lisbon')->startOfDay();
        } catch (\Throwable) {
            return null;
        }

        return $start->greaterThan(CarbonImmutable::now('Europe/Lisbon')->startOfDay()) ? $start : null;
    }

    protected function getSubject(): string
    {
        return self::laterStart($this->data)
            ? 'A tua apólice foi emitida — conta-nos como correu'
            : 'O teu seguro está ativo — conta-nos como correu';
    }

    protected function getView(): string
    {
        return 'emails.notifications.policy-created-client';
    }

    protected function getTypeKey(): string
    {
        return 'policy_created_client';
    }
}
