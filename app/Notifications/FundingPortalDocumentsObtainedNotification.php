<?php

namespace App\Notifications;

/** LF-1560 — aviso à equipa: o robô dos portais arquivou documentos de um titular. */
class FundingPortalDocumentsObtainedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);

        // Nothing obtained (session ended, nothing available): say so in the title.
        if (empty($this->data['obtained_documents'])) {
            return $ref
                ? "Não foi possível obter documentos do portal para o processo N.º {$ref}"
                : 'Não foi possível obter documentos do portal';
        }

        return $ref
            ? "Documentos obtidos automaticamente para o processo N.º {$ref}"
            : 'Documentos obtidos automaticamente do portal';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-portal-documents-obtained';
    }

    protected function getTypeKey(): string
    {
        return 'funding_portal_documents_obtained';
    }
}
