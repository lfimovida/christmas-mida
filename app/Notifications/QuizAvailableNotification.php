<?php

namespace App\Notifications;

class QuizAvailableNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $quizTitle = $this->data['quiz_title'] ?? 'Teste de avaliação';
        return "Novo teste de avaliação disponível: {$quizTitle}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.quiz-available';
    }

    protected function getTypeKey(): string
    {
        return 'quiz_available';
    }
}
