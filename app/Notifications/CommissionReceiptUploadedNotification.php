<?php

namespace App\Notifications;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-242: enviada à Direção Financeira (Liliana) quando um consultor insere o
 * recibo da sua comissão. Identifica o consultor e o período da comissão.
 */
class CommissionReceiptUploadedNotification extends BaseNotification
{
    private const MONTHS_PT = [
        1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
        5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
        9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro',
    ];

    public function __construct(array $data = [], ?Model $relatedModel = null)
    {
        // Pre-compute the human period ("Julho 2026") and the ready-to-print phrase
        // (" de Julho 2026" / "") so the blade never glues a directive to prose —
        // that is what produced the orphaned-@endif compile crash.
        if (!empty($data['month']) && !empty($data['year'])) {
            $monthName = self::MONTHS_PT[(int) $data['month']] ?? $data['month'];
            $data['period'] = "{$monthName} {$data['year']}";
        }
        $data['period_phrase'] = !empty($data['period']) ? " de {$data['period']}" : '';

        parent::__construct($data, $relatedModel);
    }

    protected function getSubject(): string
    {
        $consultant = !empty($this->data['consultant_name']) ? " — {$this->data['consultant_name']}" : '';
        $what = !empty($this->data['is_replacement'])
            ? 'Recibo de Comissão Substituído'
            : 'Novo Recibo de Comissão Inserido';

        return "{$what}{$consultant}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.commission-receipt-uploaded';
    }

    protected function getTypeKey(): string
    {
        return 'commission_receipt_uploaded';
    }
}
