<?php

namespace App\Notifications;

/**
 * LF-1138 — uma candidatura chegou pelo microsite do diretor; o aviso vai para
 * ele (Definições de Email: user_related → owner_id do candidato).
 */
class MicrositeRecruitmentSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Nova candidatura pelo seu microsite';
    }

    protected function getView(): string
    {
        return 'emails.notifications.microsite-recruitment-submitted';
    }

    protected function getTypeKey(): string
    {
        return 'microsite_recruitment_submitted';
    }
}
