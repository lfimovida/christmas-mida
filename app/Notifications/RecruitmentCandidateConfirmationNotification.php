<?php

namespace App\Notifications;

class RecruitmentCandidateConfirmationNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Candidatura Recebida - LF Imovida';
    }

    protected function getView(): string
    {
        return 'emails.notifications.recruitment-candidate-confirmation';
    }

    protected function getTypeKey(): string
    {
        return 'recruitment_candidate_confirmation';
    }
}




