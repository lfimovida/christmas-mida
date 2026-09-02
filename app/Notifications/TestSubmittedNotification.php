<?php

namespace App\Notifications;

/**
 * LF-306 — notify the DA (Diretor de Academia) when a trainee submits the test.
 */
class TestSubmittedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $traineeName = $this->data['trainee_name'] ?? 'Um formando';
        return "Formando submeteu o teste: {$traineeName}";
    }

    protected function getView(): string
    {
        return 'emails.notifications.test-submitted';
    }

    protected function getTypeKey(): string
    {
        return 'test_submitted';
    }
}
