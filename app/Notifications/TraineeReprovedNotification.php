<?php

namespace App\Notifications;

class TraineeReprovedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $traineeName = $this->data['trainee_name'] ?? 'Formando';
        return "Formando reprovado: {$traineeName}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.trainee-reproved';
    }

    protected function getTypeKey(): string
    {
        return 'trainee_reproved';
    }
}
