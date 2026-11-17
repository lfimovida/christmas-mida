<?php

namespace App\Notifications;

/** LF-1101 — a gestora pediu documentos adicionais (opcionais) ao 1.º titular. */
class FundingAdditionalDocsRequestNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Documentação adicional pedida pela sua gestora — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.funding-additional-docs-request';
    }

    protected function getTypeKey(): string
    {
        return 'funding_additional_docs_request';
    }
}
