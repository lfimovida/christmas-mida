<?php

namespace App\Notifications;

/**
 * LF-100171 — a simulação de crédito enviada à própria pessoa, a pedido dela,
 * a partir do passo opcional de contacto do simulador público.
 *
 * Vai para o endereço do formulário (form_email); os valores são os mesmos
 * que a página de resultados mostrou — cenários calculados pelo motor, com a
 * cotação do seguro de vida que ficou em sessão. Não é um documento oficial e
 * o email di-lo.
 */
class CreditSimulationSentNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'A sua simulação de crédito — Liberdade Financeira';
    }

    protected function getView(): string
    {
        return 'emails.notifications.credit-simulation-sent';
    }

    protected function getTypeKey(): string
    {
        return 'credit_simulation_sent';
    }
}
