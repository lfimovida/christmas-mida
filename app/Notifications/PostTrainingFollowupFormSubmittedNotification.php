<?php

namespace App\Notifications;

class PostTrainingFollowupFormSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $userName = $this->data['user_name'] ?? 'Utilizador';
        return "Formulário de Acompanhamento Pós-Formação Submetido ({$userName})";
    }

    protected function getView(): string
    {
        return 'emails.post-training-followup-form-submitted';
    }

    protected function getTypeKey(): string
    {
        return 'post_training_followup_form_submitted';
    }
}

