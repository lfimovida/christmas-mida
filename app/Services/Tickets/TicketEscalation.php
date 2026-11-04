<?php

namespace App\Services\Tickets;

use App\Models\SupportTicket;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LF-100391 Slice 2 (PR-2) — the one hand-off of a ticket to a human.
 *
 * Three steps, each safe to repeat:
 * 1. mark(): escalated_at and escalation_reason, written once (the first reason wins). Callers
 *    that already hold the ticket row in a transaction (process(), «Não resolvido») call it
 *    inside it, so the record and the Mida state change together.
 * 2. notifySupport(): one alert per escalation, with a fixed key per ticket, so a retry or a
 *    second path never alerts twice. It throws on failure, so the caller can retry.
 * 3. pushCard(): tries the ProjectsTasks card now (the PR-1 gate allows it once escalated_at is
 *    set); a failure stays pending and tickets:sync-projectstasks retries it.
 *
 * The ticket status is not changed: an escalated ticket stays open for the team.
 */
final class TicketEscalation
{
    /** Closed reason codes (PR-2 scope; PR-3 adds author_comment and manager_action). */
    public const MIDA_ESCALATED = 'mida_escalated';       // Mida decided a human must answer (incl. a draft for review)

    public const MIDA_FAILURE = 'mida_failure';           // generation, validation or job failure

    public const MIDA_ENQUEUE_FAILED = 'mida_enqueue_failed';

    public const AUTHOR_UNRESOLVED = 'author_unresolved'; // «Não resolvido» on a Mida answer

    public const MIDA_STALE = 'mida_stale';               // still waiting on Mida after 30 minutes

    public const REASONS = [self::MIDA_ESCALATED, self::MIDA_FAILURE, self::MIDA_ENQUEUE_FAILED,
        self::AUTHOR_UNRESOLVED, self::MIDA_STALE];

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

    /** All three steps, for a caller with no transaction of its own. */
    public static function escalate(SupportTicket $ticket, string $reason): bool
    {
        $marked = self::mark($ticket->id, $reason);
        $fresh = SupportTicket::find($ticket->id) ?? $ticket;
        self::notifySupport($fresh);
        self::pushCard($fresh);

        return $marked;
    }
}
