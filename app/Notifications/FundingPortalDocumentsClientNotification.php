<?php

namespace App\Notifications;

/** LF-1560 (fatia 2) — aviso ao titular: o que o robô obteve do portal e o que fica para carregar à mão. */
class FundingPortalDocumentsClientNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);
        $failed = ! empty($this->data['failed_documents']);
        $base = $failed ? 'Documentos do portal: alguns ficaram por obter' : 'Documentos obtidos do portal';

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
