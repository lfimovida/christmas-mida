<?php

namespace App\Notifications;

/**
 * LF-1131 — aviso a quem recebeu uma lead do simulador de crédito.
 *
 * A Super Gestor(a) de Crédito distribui as leads (decisão do Francisco,
 * 29/08). Sem este email a atribuição só existiria dentro da aplicação, e a
 * pessoa teria de abrir a listagem por hábito para descobrir que tem trabalho.
 *
 * Destinatário resolvido por `user_related` sobre `assigned_user_id` — muda a
 * cada atribuição, por isso não pode ser uma lista de papéis.
 */
class CreditSimulationLeadAssignedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $name = $this->data['lead_name'] ?? null;

        return $name
            ? "Lead do Simulador Atribuída — {$name}"
            : 'Lead do Simulador Atribuída';
    }

    protected function getView(): string
    {
        return 'emails.notifications.credit-simulation-lead-assigned';
    }

    protected function getTypeKey(): string
    {
        return 'credit_simulation_lead_assigned';
    }
}
