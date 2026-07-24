<?php

namespace App\Notifications;

use Illuminate\Database\Eloquent\Model;

class CommissionStatusChangedNotification extends BaseNotification
{
    private const MONTHS_PT = [
        1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
        5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
        9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
    ];

    public function __construct(array $data = [], ?Model $relatedModel = null)
    {
        // Pre-compute the human period ("Julho 2026") so the view stays dumb
        // and the value survives queue serialization.
        if (!empty($data['month']) && !empty($data['year'])) {
            $monthName = self::MONTHS_PT[(int) $data['month']] ?? $data['month'];
            $data['period'] = "{$monthName} {$data['year']}";
        }

        parent::__construct($data, $relatedModel);
    }

    protected function getSubject(): string
    {
        $period = isset($this->data['period']) ? " — {$this->data['period']}" : '';
        return "Estado da Comissão Atualizado{$period}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.commission-status-changed';
    }

    protected function getTypeKey(): string
    {
        return 'commission_status_changed';
    }
}
