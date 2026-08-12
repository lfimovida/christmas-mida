<?php

namespace App\Notifications;

/**
 * Optional copy to the Super Gestor(a) de Crédito (CreditManager) when a
 * credit process is assigned/reassigned to a Gestor(a) de Crédito (LF-148).
 * Type key: gc_process_assigned_cm_copy — toggled independently from the
 * GC's own notification in /admin/definicoes-email.
 */
class GcProcessAssignedCmCopyNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $number = $this->data['proposal_number'] ?? null;
        return $number
            ? "Gestor(a) de Crédito atribuída — {$number}"
            : 'Gestor(a) de Crédito atribuída a processo';
    }

    protected function getView(): string
    {
        return 'emails.notifications.gc-process-assigned-cm-copy';
    }

    protected function getTypeKey(): string
    {
        return 'gc_process_assigned_cm_copy';
    }
}
