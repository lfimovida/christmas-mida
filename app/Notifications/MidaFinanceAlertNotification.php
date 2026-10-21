<?php

namespace App\Notifications;

use Illuminate\Database\Eloquent\Model;

final class MidaFinanceAlertNotification extends BaseNotification
{
    public function __construct(array $data = [], ?Model $relatedModel = null)
    {
        parent::__construct(array_intersect_key($data, array_flip(['status', 'basis', 'currency', 'amount', 'threshold', 'from', 'until', 'incomplete'])));
    }

    public function via($notifiable): array
    {
        return []; // Delivery policy and recipients still require approval.
    }

    public function shouldSend($notifiable, string $channel): bool
    {
        return false;
    }

    protected function getSubject(): string
    {
        return 'Mida — Limite financeiro '.(($this->data['status'] ?? null) === 'reached' ? 'atingido' : 'ultrapassado');
    }

    protected function getView(): string
    {
        return 'emails.notifications.mida-finance-alert';
    }

    protected function getTypeKey(): string
    {
        return 'mida_finance_alert';
    }
}
