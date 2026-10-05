<?php

namespace App\Notifications;

/**
 * LF-9 — avisa o formando, por email, de que foi inscrito numa turma e que a
 * formação está marcada / prestes a começar.
 */
class TraineeEnrolledInClassNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $class = $this->data['class_name'] ?? null;

        return $class
            ? "Tens formação marcada: {$class}"
            : 'Tens formação marcada na Academia';
    }

    protected function getView(): string
    {
        return 'emails.notifications.trainee-enrolled-in-class';
    }

    protected function getTypeKey(): string
    {
        return 'trainee_enrolled_in_class';
    }
}
