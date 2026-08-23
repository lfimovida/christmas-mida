<?php

namespace App\Notifications;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-242: enviada à Gestora de Crédito quando um consultor insere o recibo da
 * sua comissão. Identifica o consultor e o período da comissão.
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
        $consultant = !empty($this->data['consultant_name']) ? " — {$this->data['consultant_name']}" : '';
        return "Novo Recibo de Comissão Inserido{$consultant}";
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
