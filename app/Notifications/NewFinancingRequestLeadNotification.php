<?php

namespace App\Notifications;

/**
 * LF-100248 — internal alert that someone sent the public financing form. It
 * now creates a lead in the Lead Centre (not a process), so the alert points to
 * the lead.
 */
class NewFinancingRequestLeadNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $name = $this->data['lead_name'] ?? null;

        // Repeat request on a lead someone already works (see FinanciamentoController::store).
        if (! empty($this->data['assigned_name'])) {
            return $name
                ? "Pedido de Financiamento Repetido — {$name}"
                : 'Pedido de Financiamento Repetido';
        }

        return $name
            ? "Novo Pedido de Financiamento — {$name}"
            : 'Novo Pedido de Financiamento';
    }

    protected function getView(): string
    {
        return 'emails.notifications.new-financing-request-lead';
    }

    protected function getTypeKey(): string
    {
        return 'new_financing_request_lead';
    }
}
