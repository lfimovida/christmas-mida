<?php

namespace App\Notifications;

use App\Models\User;
use App\Services\EmailNotificationService;

/**
 * LF-100307 — apólices que entraram em risco numa sincronização RVS.
 *
 * Uma notificação por consultor por sincronização, com a lista em
 * $data['policies'] (ver AtRiskAlertService). Ao contrário do resto das
 * notificações, o sino recebe-a SEMPRE e o email só quando o tipo está ligado
 * em Admin → Definições de Email: o consultor precisa de a ver para «ir tratar
 * mais tarde», mesmo que o email esteja desligado.
 */
class PolicyPaymentAtRiskNotification extends BaseNotification
{
    public function via($notifiable): array
    {
        $mail = EmailNotificationService::isEnabled($this->getTypeKey());

        if ($notifiable instanceof User) {
            return $mail ? ['mail', 'database'] : ['database'];
        }

        return $mail ? ['mail'] : [];
    }

    protected function getSubject(): string
    {
        $count = (int) ($this->data['count'] ?? 1);

        if ($count > 1) {
            return "{$count} apólices em risco de cancelamento";
        }

        $number = $this->data['policy_number'] ?? ($this->data['policies'][0]['policy_number'] ?? '');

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
