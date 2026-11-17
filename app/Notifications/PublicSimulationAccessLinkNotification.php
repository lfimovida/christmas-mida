<?php

namespace App\Notifications;

/**
 * LF-100637 — o link de uso único para «Consultar Simulações». Vai só para o
 * endereço indicado na consulta (form_email): quem abre as simulações prova
 * que lê esse email. Gated pelas Definições de Email, tipo
 * `public_simulation_access_link`.
 */
class PublicSimulationAccessLinkNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Acesso às suas simulações - LF Seguros';
    }

    protected function getView(): string
    {
        return 'emails.notifications.public-simulation-access-link';
    }

    protected function getTypeKey(): string
    {
        return 'public_simulation_access_link';
    }
}
