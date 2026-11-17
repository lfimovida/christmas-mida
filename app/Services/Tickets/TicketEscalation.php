<?php

namespace App\Services\Tickets;

use App\Models\SupportTicket;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LF-100391 Slice 2 (PR-2) — the one hand-off of a ticket to a human.
 *
 * Three steps, each safe to repeat:
 * 1. mark(): escalated_at and escalation_reason, written once (the first reason wins). It is only
 *    ever called inside the caller's transaction that also moves the Mida state to «escalated»
 *    (process(), the enqueue fallback, «Não resolvido», the stale recovery and, from PR-3,
 *    fromHumanAction()), so the record and the state change together and the pending-alert
 *    recovery can find it.
 * 2. notifySupport(): one alert per escalation, with a fixed key per ticket, so a retry or a
 *    second path never alerts twice. It throws on failure, so the caller can retry.
 * 3. pushCard(): tries the ProjectsTasks card now (the PR-1 gate allows it once escalated_at is
 *    set); a failure stays pending and tickets:sync-projectstasks retries it.
 *
 * The ticket status is not changed: an escalated ticket stays open for the team.
 *
 * PR-3 adds fromHumanAction(): a person writing on, or moving, a ticket Mida still holds.
 */
final class TicketEscalation
{
    /** Closed reason codes. */
    public const MIDA_ESCALATED = 'mida_escalated';       // Mida decided a human must answer (incl. a draft for review)

    public const MIDA_FAILURE = 'mida_failure';           // generation, validation or job failure

    public const MIDA_ENQUEUE_FAILED = 'mida_enqueue_failed';

    public const AUTHOR_UNRESOLVED = 'author_unresolved'; // «Não resolvido» on a Mida answer

    public const MIDA_STALE = 'mida_stale';               // still waiting on Mida after 30 minutes

    public const AUTHOR_COMMENT = 'author_comment';       // PR-3 (D3): the author wrote while Mida held the ticket

    public const MANAGER_COMMENT = 'manager_comment';     // PR-3 (D4): a manager wrote on it

    public const MANAGER_STATUS = 'manager_status';       // PR-3 (D4): a manager moved it to an open status

    public const REASONS = [self::MIDA_ESCALATED, self::MIDA_FAILURE, self::MIDA_ENQUEUE_FAILED,
        self::AUTHOR_UNRESOLVED, self::MIDA_STALE, self::AUTHOR_COMMENT, self::MANAGER_COMMENT, self::MANAGER_STATUS];

    /** Shown to managers on the ticket (Admin → Tickets); fixed text, no ticket content. */
    private const HUMAN_ACTION_EXPLANATIONS = [
        self::AUTHOR_COMMENT => 'O autor respondeu no ticket enquanto este estava com a MIDA. A equipa humana deve continuar.',
        self::MANAGER_COMMENT => 'Um gestor respondeu no ticket. A equipa humana continua; a MIDA já não responde.',
        self::MANAGER_STATUS => 'Um gestor alterou o estado do ticket. A equipa humana continua; a MIDA já não responde.',
    ];

    /**
     * PR-3 (D3/D4): a person acting on a ticket that is still in Mida's automatic flow (Mida
     * state «queued» or «answered», ticket open or in review) takes it out of that flow: the Mida
     * state becomes «escalated» with this reason, escalated_at is marked, and for the author's
     * comment support is alerted (a manager's own action needs no alert: that manager is the
     * human support). Any other ticket (no Mida record, already escalated or invalidated,
     * resolved or closed) is left as it is, so repeats are no-ops.
     *
     * Must run inside the caller's transaction, on the row it locked for update, before any
     * invalidateMidaAutomation(): the row lock orders it against process()'s publishing
     * transaction, which then finds the state no longer «queued» and publishes nothing; and the
     * alert, written in the same transaction, is kept only with the comment or status change.
     * notified=true: the alert (or its deliberate absence) is done here, so the pending-alert
     * recovery and a late job deliver nothing more. The card is the caller's to push after
     * the commit. True when this call took the ticket out of the automatic flow.
     */
    public static function fromHumanAction(SupportTicket $ticket, string $reason): bool
    {
        if (! isset(self::HUMAN_ACTION_EXPLANATIONS[$reason])) {
            throw new \InvalidArgumentException('Unknown human-action escalation reason.');
        }
        $audit = $ticket->mida_automation;
        if (! in_array($audit['state'] ?? null, ['queued', 'answered'], true)
            || ! in_array($ticket->status, [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_REVIEW], true)) {
            return false;
        }
        $ticket->forceFill(['mida_automation' => [...$audit, 'state' => 'escalated', 'reason' => $reason,
            'explanation' => self::HUMAN_ACTION_EXPLANATIONS[$reason], 'escalated_from' => $audit['state'],
            'completed_at' => now()->toISOString(), 'notified' => true,
            'author_informed' => (bool) ($audit['author_informed'] ?? false)]])->save();
        self::mark($ticket->id, $reason);
        if ($reason === self::AUTHOR_COMMENT) {
            self::notifySupport($ticket);
        }

        return true;
    }

    /** True when this call escalated the ticket; false when it already was. */
    public static function mark(int $ticketId, string $reason): bool
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new \InvalidArgumentException('Unknown escalation reason.');
        }
        $marked = SupportTicket::whereKey($ticketId)->whereNull('escalated_at')->toBase()
            ->update(['escalated_at' => now(), 'escalation_reason' => $reason]) === 1;
        if ($marked) {
            Log::info('Ticket escalated to support', ['ticket_id' => $ticketId, 'reason' => $reason]);
        }

        return $marked;
    }

    /** The escalation alert to support (assignee or managers); repeats are no-ops. */
    public static function notifySupport(SupportTicket $ticket): void
    {
        SupportTicketReplyNotifier::notifySupport($ticket, 'escalation:'.$ticket->id);
    }

    /** Try the card now; never throws, a failure is retried by the sweep. */
    public static function pushCard(SupportTicket $ticket): void
    {
        if (! ProjectsTasksTicketSync::isConfigured()) {
            return;
        }
        try {
            ProjectsTasksTicketSync::push($ticket);
        } catch (Throwable $e) {
            Log::warning('Escalated ticket card not sent; the sweep retries', ['ticket_id' => $ticket->id, 'exception' => get_class($e)]);
        }
    }
}
