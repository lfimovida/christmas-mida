<?php

namespace App\Notifications;

class RecruitmentFormSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Nova Candidatura - Recrutamento';
    }

    protected function getView(): string
    {
        return 'emails.notifications.recruitment-form-submitted';
    }

    protected function getTypeKey(): string
    {
        return 'recruitment_form_submitted';
    }
}





