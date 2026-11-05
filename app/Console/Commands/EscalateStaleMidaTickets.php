<?php

namespace App\Console\Commands;

use App\Models\SupportTicket;
use App\Services\Tickets\MidaAutomaticTicketSupport;
use App\Services\Tickets\MidaTicketSuggestionService;
use App\Services\Tickets\ProjectsTasksTicketSync;
use App\Services\Tickets\TicketEscalation;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LF-100391 Slice 2 (PR-2) — a ticket still waiting on Mida 30 minutes on goes to a human
 * (reason mida_stale): the worker stopped without its failure handler, the «queued» write failed,
 * or the flag was turned off after the ticket was admitted (D8). It runs whatever the flag.
 *
 * Protection against a job that is still working: the job holds `mida-ticket-auto:{id}` for the
 * whole analysis, so a ticket whose lock is taken is left for the next run. Once escalated, a job
 * that runs later finds the state no longer «queued» and publishes nothing.
 */
class EscalateStaleMidaTickets extends Command
{
    use DetectsLostConnections;

    protected $signature = 'tickets:escalate-stale-mida';

    protected $description = 'Passa a humano os tickets que esperam pela MIDA há mais de 30 minutos';

    private const OPEN = [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_REVIEW];

    public function handle(): int
    {
        $escalated = 0;
        $failed = 0;
        // Every candidate, in chunks (no window: escalated tickets leave the set, so nothing waits).
        // Review of dcd549029 (HIGH-1): never an anonymised ticket, also one purged with NULL.
        SupportTicket::query()->whereNotAnonymised()->whereIn('status', self::OPEN)->whereNull('escalated_at')
            ->where(fn ($q) => $q->where('mida_automation->state', 'queued')
                ->orWhere(fn ($d) => $d->whereRaw('BINARY `projectstasks_card_mode` = ?', [SupportTicket::CARD_ON_ESCALATION])
                    ->whereNull('mida_automation')))
            ->chunkById(100, function ($tickets) use (&$escalated, &$failed) {
                foreach ($tickets as $ticket) {
                    try {
                        $escalated += $this->escalateIfStale($ticket) ? 1 : 0;
                    } catch (Throwable $e) {
                        if ($this->causedByLostConnection($e)) {
                            throw $e;
                        }
                        $failed++;
                        Log::warning('Stale Mida ticket not escalated, will retry', ['ticket_id' => $ticket->id, 'exception' => get_class($e)]);
                    }
                }
            });
        $this->info("Tickets passados a humano por espera da MIDA: {$escalated}.");

        // Second pass: an escalation process() recorded whose alert never went out (the flag was
        // turned off before delivery, or the alert kept failing until the job gave up). The queued
        // pass above never sees these: they are already escalated. Only PR-2 escalations
        // (escalated_at set) with notified explicitly false; delivery is idempotent.
        $delivered = 0;
        $support = app(MidaAutomaticTicketSupport::class);
        SupportTicket::query()->whereNotNull('escalated_at')->where('mida_automation->state', 'escalated')
            ->chunkById(100, function ($tickets) use ($support, &$delivered, &$failed) {
                foreach ($tickets as $ticket) {
                    if (($ticket->mida_automation['notified'] ?? null) !== false) {
                        continue;
                    }
                    try {
                        $delivered += $support->deliverPendingEscalation($ticket->id) ? 1 : 0;
                    } catch (Throwable $e) {
                        if ($this->causedByLostConnection($e)) {
                            throw $e;
                        }
                        $failed++;
                        Log::warning('Pending escalation alert not delivered, will retry', ['ticket_id' => $ticket->id, 'exception' => get_class($e)]);
                    }
                }
            });
        $this->info("Alertas de escalamento pendentes entregues: {$delivered}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function escalateIfStale(SupportTicket $ticket): bool
    {
        if (! $this->stale($ticket)) {
            return false;
        }
        $lock = Cache::lock('mida-ticket-auto:'.$ticket->id, 600);
        if (! $lock->get()) {
            return false; // a job is analysing it right now
        }
        try {
            $escalated = DB::transaction(function () use ($ticket) {
                $row = SupportTicket::whereKey($ticket->id)->lockForUpdate()->first();
                $state = $row?->mida_automation['state'] ?? null;
                if (! $row || $row->isAnonymised() || $row->escalated_at !== null || ! in_array($row->status, self::OPEN, true)
                    || ! ($state === 'queued' || ($row->mida_automation === null && $row->projectstasks_card_mode === SupportTicket::CARD_ON_ESCALATION))
                    || ! $this->stale($row)) {
                    return false;
                }
                $fingerprint = $row->mida_automation['fingerprint'] ?? null;
                // Same record shape as the other escalations; notified=true: the alert below is the
                // only one, and a job that runs later will not deliver another.
                $row->forceFill(['mida_automation' => ['state' => 'escalated', 'fingerprint' => $fingerprint,
                    'reason' => 'service_failure', 'explanation' => MidaTicketSuggestionService::REASONS['service_failure'],
                    'provenance' => ['kind' => 'escalation', 'fingerprint' => $fingerprint, 'rule_id' => 'automatic.stale',
                        'classification' => 'unknown', 'status_from' => $row->status, 'status_to' => $row->status,
                        'requires_human_review' => true, 'body_sha256' => null, 'verification_sha256' => null,
                        'manual_coverage' => null, 'reason' => 'service_failure', 'sources' => []],
                    'queued_at' => $row->mida_automation['queued_at'] ?? null,
                    'completed_at' => now()->toISOString(), 'notified' => true, 'author_informed' => false]])->save();

                $marked = TicketEscalation::mark($row->id, TicketEscalation::MIDA_STALE);
                // Inside the transaction: if the alert fails, nothing is kept and the next run tries
                // again (the per-ticket key spares anyone already alerted).
                TicketEscalation::notifySupport($row);

                return $marked;
            });
        } finally {
            $lock->release();
        }
        if ($escalated) {
            TicketEscalation::pushCard(SupportTicket::find($ticket->id));
        }

        return $escalated;
    }

    /** 30 real minutes since it was queued (exact UTC instant) or, with no queue record, since creation. */
    private function stale(SupportTicket $ticket): bool
    {
        $queuedAt = $ticket->mida_automation['queued_at'] ?? null;
        if (is_string($queuedAt)) {
            try {
                return CarbonImmutable::parse($queuedAt)->getTimestamp() <= now()->getTimestamp() - ProjectsTasksTicketSync::FAILSAFE_MINUTES * 60;
            } catch (Throwable) {
                // An unreadable record falls back to created_at.
            }
        }

        return ProjectsTasksTicketSync::olderThanFailsafe($ticket);
    }
}
