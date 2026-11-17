<?php

namespace App\Notifications;

class FundingDocumentsRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        // The screen label («Crédito Empresarial (Hipotecário)», «Crédito Pessoal
        // (Novo Banco)»), not the stored value; legacy free-text types as they are.
        $type = \App\Support\FinancingType::labelOrGeneric($this->data['financing_type'] ?? null, 'financiamento');
        return "Documentos necessários — {$type}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-documents-request';
    }

    protected function getTypeKey(): string
    {
        return 'funding_documents_request';
    }
}
