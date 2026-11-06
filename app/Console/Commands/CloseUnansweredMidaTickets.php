<?php

namespace App\Console\Commands;

use App\Models\SupportTicket;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Services\Tickets\SupportTicketReplyNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LF-100391 Slice 2 (PR-4, D5–D8) — a published Mida answer the author never reacted to:
 * one in-app reminder 120 hours after the answer was published, then the ticket is closed with
 * closure_reason=no_reply at 168 hours. Elapsed real time from the publication instant
 * (mida_automation.completed_at, written in UTC with the answer comment), never wall-clock time.
 *
 * Only deferred-card tickets (Q4) whose Mida state is still «answered», with no feedback, no
 * comment after the answer, still open, never escalated and not anonymised. Any human action
 * (a reply, «Não resolvido», a manager's status change) moves the state off «answered» (PR-3),
 * so the cycle stops by itself. It runs whatever the Mida flag (D8) and starts no Mida work.
 *
 * Every decision is re-read under the row lock that the controller's comment, feedback and
 * update also take, so a human action and this command are serialised. No HTTP is made inside
 * the transaction: the reminder is a database notification only (Q2) and a ProjectsTasks card
 * is never pushed from here (a closed deferred ticket without a card can never get one).
 */
class CloseUnansweredMidaTickets extends Command
{
    use DetectsLostConnections;

    public const REMIND_AFTER_HOURS = 120;

    public const CLOSE_AFTER_HOURS = 168;

    // pt-PT text approved by Francisco (Q3, 05/11).
    public const CLOSURE_NOTE = 'Ticket fechado automaticamente: a resposta da MIDA ficou 7 dias sem confirmação. Se precisar de mais ajuda, abra um novo ticket.';

    /** Carbon toISOString(): UTC, six fraction digits, literal Z (e.g. 2026-06-01T10:00:00.000000Z). */
    private const CANONICAL_FORMAT = 'Y-m-d\TH:i:s.u\Z';

    private const CANONICAL_UTC = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/';

    private const CANONICAL_UTC_SQL = '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[.][0-9]{6}Z\z';

    protected $signature = 'tickets:close-unanswered-mida';

    protected $description = 'Lembra o autor de uma resposta da MIDA ao fim de 5 dias e fecha o ticket ao fim de 7 sem reação';

    private const OPEN = [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_REVIEW];

    public function handle(): int
    {
        $done = ['reminded' => 0, 'closed' => 0];
        $failed = 0;
        $now = now();
        // Prefilter only (publishedAt() decides under the lock). Restricted to the canonical shape
        // of now()->toISOString() (UTC, fixed width), where string order is time order, so it keeps
        // every value publishedAt() accepts and no other shape.
        $remindBy = $now->copy()->utc()->subHours(self::REMIND_AFTER_HOURS)->format(self::CANONICAL_FORMAT);
        $closeBy = $now->copy()->utc()->subHours(self::CLOSE_AFTER_HOURS)->format(self::CANONICAL_FORMAT);
        SupportTicket::query()->whereNotAnonymised()->whereIn('status', self::OPEN)
            ->whereNull('escalated_at')->whereNull('closure_reason')
            ->whereRaw('BINARY `projectstasks_card_mode` = ?', [SupportTicket::CARD_ON_ESCALATION])
            ->where('mida_automation->state', 'answered')->whereNull('mida_automation->closed_no_reply_at')
            ->whereRaw("BINARY JSON_UNQUOTE(JSON_EXTRACT(`mida_automation`, '$.completed_at')) REGEXP ?", [self::CANONICAL_UTC_SQL])
            ->where('mida_automation->completed_at', '<=', $remindBy)
            ->where(fn ($q) => $q->whereNull('mida_automation->reminded_at')->orWhere('mida_automation->completed_at', '<=', $closeBy))
            ->select('id')
            ->chunkById(100, function ($tickets) use (&$done, &$failed) {
                foreach ($tickets as $ticket) {
                    try {
                        $action = $this->advance($ticket->id);
                        if ($action !== null) {
                            $done[$action]++;
                        }
                    } catch (Throwable $e) {
                        if ($this->causedByLostConnection($e)) {
                            throw $e;
                        }
                        $failed++;
                        Log::warning('Unanswered Mida ticket not advanced, will retry', ['ticket_id' => $ticket->id, 'exception' => get_class($e)]);
                    }
                }
            });
        $this->info("Lembretes enviados: {$done['reminded']}. Tickets fechados sem resposta: {$done['closed']}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** 'reminded', 'closed' or null (nothing due). A failure rolls everything back for the next run. */
    private function advance(int $id): ?string
    {
        return DB::transaction(function () use ($id) {
            $row = SupportTicket::whereKey($id)->lockForUpdate()->first();
            $published = $row ? $this->publishedAt($row) : null;
            if ($published === null) {
                return null;
            }
            $now = now();
            $audit = $row->mida_automation;
            if ($now->gte($published->addHours(self::CLOSE_AFTER_HOURS))) {
                // A late first run closes without a reminder: it could no longer be acted on.
                $from = $row->status;
                $row->forceFill(['status' => SupportTicket::STATUS_CLOSED, 'closed_at' => $now, 'closure_reason' => 'no_reply',
                    // Kept after a reopen (which clears closure_reason): the history, and never a second cycle.
                    'mida_automation' => [...$audit, 'closed_no_reply_at' => $now->toISOString()]])->save();
                $row->comments()->create(['user_id' => null, 'body' => self::CLOSURE_NOTE,
                    'status_from' => $from, 'status_to' => SupportTicket::STATUS_CLOSED]);
                Log::info('Ticket closed with no reply to the Mida answer', ['ticket_id' => $id]);

                return 'closed';
            }
            if (isset($audit['reminded_at']) || $now->lt($published->addHours(self::REMIND_AFTER_HOURS))) {
                return null;
            }
            // Same transaction as the marker: a failed notification keeps nothing and the next run
            // retries; the fixed key makes a second delivery a no-op.
            SupportTicketReplyNotifier::notifyAuthor($row, SupportTicketSiteAlertNotification::REMINDER, null, false, 'mida-reminder');
            $row->forceFill(['mida_automation' => [...$audit, 'reminded_at' => $now->toISOString()]])->save();

            return 'reminded';
        });
    }

    /** The answer's publication instant, or null when the automatic cycle does not apply. */
    private function publishedAt(SupportTicket $row): ?CarbonImmutable
    {
        $audit = $row->mida_automation;
        if ($row->isAnonymised() || ! in_array($row->status, self::OPEN, true) || $row->escalated_at !== null
            || $row->closure_reason !== null || $row->projectstasks_card_mode !== SupportTicket::CARD_ON_ESCALATION
            || ($audit['state'] ?? null) !== 'answered' || ! empty($audit['feedback']) || isset($audit['closed_no_reply_at']) || ! is_string($audit['completed_at'] ?? null)) {
            return null;
        }
        // The Mida answer must still be the last word (a comment written before PR-3, which did not
        // escalate on replies, would otherwise be ignored).
        $last = $row->comments()->reorder()->latest('id')->first();
        if (! $last || $last->mida_key === null || ($last->mida_provenance['kind'] ?? null) !== 'answer'
            || ($last->mida_provenance['fingerprint'] ?? null) !== ($audit['fingerprint'] ?? null)) {
            return null;
        }
        // Review of 909cbdbaf (LOW): only the exact form the writers produce, never Carbon's lenient
        // parse (relative words, other offsets, overflowed dates). The round trip rejects 30 February.
        $completed = $audit['completed_at'];
        if (preg_match(self::CANONICAL_UTC, $completed) !== 1) {
            return null;
        }
        $at = CarbonImmutable::createFromFormat(self::CANONICAL_FORMAT, $completed, 'UTC');

        return $at !== false && $at->format(self::CANONICAL_FORMAT) === $completed ? $at : null;
    }
}
