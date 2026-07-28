<?php

namespace App\Notifications;

/**
 * Sent to the agent associated with a credit process (creator_id) when a
 * Gestor(a) de Crédito is assigned or reassigned to it (LF-148).
 *
 * Processes created by anyone outside the credit roles start unassigned and sit
 * in the "Por Atribuir" queue, so the agent who submitted one has no way of
 * knowing when — or to whom — it was finally handed. This closes that gap: he
 * learns who now handles his process, and learns again if the handler changes.
 *
 * Type key: gc_process_assigned_agent — toggled independently from the GC's own
 * notification in /admin/definicoes-email.
 */
class GcProcessAssignedAgentNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        $number = $this->data['proposal_number'] ?? null;

        // Reassignment reads differently from a first assignment: the agent
        // already knew someone was handling it, what changed is who.
        $changed = !empty($this->data['previous_gc_name']);
        $label = $changed
            ? 'Gestor(a) de Crédito alterada'
            : 'Gestor(a) de Crédito atribuída ao teu processo';

        return $number ? "{$label} — {$number}" : $label;
    }

    protected function getView(): string
    {
        return 'emails.notifications.gc-process-assigned-agent';
    }

    protected function getTypeKey(): string
    {
        return 'gc_process_assigned_agent';
    }
}
