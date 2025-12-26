<?php

namespace App\Notifications;

class PostTrainingFollowupFormSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $type = $this->data['question_set_type'] ?? 'academia';
        $typeLabel = $type === 'academy' ? 'Academia' : 'Marketing';
        $userName = $this->data['user_name'] ?? 'Utilizador';
        return "Formulário de Acompanhamento Pós-Formação Submetido - {$typeLabel} ({$userName})";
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

