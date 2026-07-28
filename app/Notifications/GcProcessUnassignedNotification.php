<?php

namespace App\Notifications;

/**
 * Sent when a credit process is created without a Gestor(a) de Crédito (LF-148)
 * to everyone who can assign one: the CEO, the Super Gestor(a) and the DDJ of
 * that particular structure (resolved via Proposal::structure_ddj_id).
 *
 * Distinct from new_funding_proposal, which announces every new process
 * regardless of assignment and says nothing about it. This one fires only when
 * there is a decision to make, which is the part they act on.
 *
 * Type key: gc_process_unassigned.
 */
class GcProcessUnassignedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $number = $this->data['proposal_number'] ?? null;

        return $number
            ? "Processo à espera de Gestor(a) de Crédito — {$number}"
            : 'Processo à espera de Gestor(a) de Crédito';
    }

    protected function getView(): string
    {
        return 'emails.notifications.gc-process-unassigned';
    }

    protected function getTypeKey(): string
    {
        return 'gc_process_unassigned';
    }
}
