<?php

namespace App\Notifications;

/**
 * LF-1654 — aviso à Diretora Financeira: quem entrou na janela de renovação
 * do curso PDEADS e quem ficou com o curso expirado. Um resumo por dia (só
 * quando há novidades), não um email por pessoa: no primeiro dia depois do
 * deploy todos os já expirados chegavam de uma vez.
 */
class PdeadsRenewalNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $entering = count($this->data['entering'] ?? []);
        $expired = count($this->data['expired'] ?? []);

        $parts = [];
        if ($expired > 0) {
            $parts[] = $expired === 1 ? '1 curso expirado' : "{$expired} cursos expirados";
        }
        if ($entering > 0) {
            $parts[] = $entering === 1 ? '1 renovação a aproximar-se' : "{$entering} renovações a aproximar-se";
        }

        return 'Curso PDEADS: ' . ($parts !== [] ? implode(' e ', $parts) : 'renovações');
    }

    protected function getView(): string
    {
        return 'emails.notifications.pdeads-renewal';
    }

    protected function getTypeKey(): string
    {
        return 'pdeads_renewal';
    }
}
