<?php

namespace App\Notifications;

/**
 * LF-1409 — o lembrete mensal para rever a Euribor, a TAEG e o Imposto do Selo
 * dos simuladores. Enviado pelo comando reminders:simulator-rates; os valores
 * chegam já formatados em $data (SendSimulatorRatesReminder::currentValues()).
 */
class SimulatorRatesMonthlyReminderNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $month = !empty($this->data['month']) ? " — {$this->data['month']}" : '';

        return "Lembrete: atualizar Euribor, TAEG e Imposto do Selo{$month}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.simulator-rates-monthly-reminder';
    }

    protected function getTypeKey(): string
    {
        return 'simulator_rates_monthly_reminder';
    }
}
