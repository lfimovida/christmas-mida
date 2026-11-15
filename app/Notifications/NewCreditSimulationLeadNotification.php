<?php

namespace App\Notifications;

/**
 * LF-1131 — aviso interno de que entrou uma lead pelo simulador de crédito
 * público (/simular-credito).
 *
 * Espelha o new_funding_proposal, que já faz isto para os pedidos de
 * financiamento vindos do site: sem este email a lead fica à espera que alguém
 * se lembre de abrir a listagem.
 */
class NewCreditSimulationLeadNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $name = $this->data['lead_name'] ?? null;

        // LF-100637 — não é uma lead nova nem é certo que seja esta pessoa.
        if (! empty($this->data['contacts_unconfirmed'])) {
            return 'Submissão por confirmar no Simulador de Crédito';
        }

        return $name
            ? "Nova Lead do Simulador de Crédito — {$name}"
            : 'Nova Lead do Simulador de Crédito';
    }

    protected function getView(): string
    {
        return 'emails.notifications.new-credit-simulation-lead';
    }

    protected function getTypeKey(): string
    {
        return 'new_credit_simulation_lead';
    }
}
