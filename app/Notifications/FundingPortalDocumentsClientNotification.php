<?php

namespace App\Notifications;

/**
 * LF-1560 (fatia 2) / LF-1628 — o email ao titular quando termina a sessão do
 * robô dos portais: o que foi obtido, o que fica para carregar à mão e se o
 * acesso ao portal foi encerrado. O assunto só diz «acesso encerrado» quando o
 * serviço o confirmou (o robô terminou a sessão no portal, ou ninguém entrou).
 */
class FundingPortalDocumentsClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        $portal = $this->data['portal_label'] ?? 'portal';
        $base = "Documentos do {$portal}: " . (! empty($this->data['access_closed']) ? 'acesso encerrado' : 'sessão terminada');

        return $ref ? "{$base} — Processo {$ref}" : $base;
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-portal-documents-client';
    }

    protected function getTypeKey(): string
    {
        return 'funding_portal_documents_client';
    }
}
