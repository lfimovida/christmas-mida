<?php

namespace App\Notifications;

class PostTrainingFollowupFormSentNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $type = $this->data['question_set_type'] ?? 'academia';
        $typeLabel = $type === 'academy' ? 'Academia' : 'Marketing';
        return "Novo Formulário de Acompanhamento Pós-Formação - {$typeLabel}";
    }

    protected function getView(): string
    {
        return 'emails.post-training-followup-form-sent';
    }

    protected function getTypeKey(): string
    {
        return 'post_training_followup_form_sent';
    }
}

