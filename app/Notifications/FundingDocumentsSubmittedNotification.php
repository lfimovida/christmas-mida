<?php

namespace App\Notifications;

class FundingDocumentsSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $ref = $this->data['proposal_number']
            ?? (isset($this->data['proposal_id']) ? '#' . $this->data['proposal_id'] : null);

        // LF-1459: a resposta do cliente pelo link do «Enviar email ao
        // cliente» usa este mesmo aviso (o mesmo interruptor e destinatários).
        if (!empty($this->data['signed_reply'])) {
            return $ref
                ? "Cliente respondeu com documento assinado — Processo {$ref}"
                : 'Cliente respondeu com documento assinado';
        }

        return $ref
            ? "Cliente submeteu documentos — Proposta {$ref}"
            : 'Cliente submeteu documentos da proposta';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-documents-submitted';
    }

    protected function getTypeKey(): string
    {
        return 'funding_documents_submitted';
    }
}
