<?php

namespace App\Services\Tickets;

use App\Jobs\AnalyzeSupportTicket;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Notifications\SupportTicketSiteAlertNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class MidaAutomaticTicketSupport
{
    /** Shown to managers on an answered ticket (Admin → Tickets, ticket page). */
    public const ANSWERED = [
        'full' => 'A MIDA publicou uma resposta automática fundamentada no manual. O autor pode indicar se resolveu.',
        'partial' => 'A MIDA publicou uma resposta automática em parte fundamentada no manual; o resto vem do conhecimento geral e está assinalado. O autor pode indicar se resolveu.',
        'none' => 'A MIDA publicou uma resposta automática de conhecimento geral, assinalada como não vindo do manual. O autor pode indicar se resolveu.',
    ];

    public function __construct(private MidaTicketSuggestionService $suggestions) {}

    public static function enabled(): bool
    {
        return (bool) config('mida_ticket_support.enabled', false);
    }

    /** LF-100391 Slice 2: the tickets Mida analyses, so their ProjectsTasks card waits (D2). */
    public static function admits(string $category): bool
    {
        return self::enabled() && $category === 'duvida';
    }

    /** Queued payload contains only an ID and hash, never customer/ticket text. */
    public static function fingerprint(SupportTicket $ticket): string
    {
        return hash('sha256', json_encode($ticket->only(['id', 'user_id', 'category', 'title', 'description',
            'status', 'assigned_to', 'process_reference', 'proposal_id', 'real_estate_process_id',
            'attachment_path']), JSON_THROW_ON_ERROR));
    }

    public function schedule(SupportTicket $ticket): void
    {
        if (! self::admits($ticket->category)) {
            return;
        }
        $fingerprint = self::fingerprint($ticket);
        try {
            $claimed = SupportTicket::whereKey($ticket->id)->whereNull('mida_automation')->toBase()->update([
                'mida_automation' => json_encode(['state' => 'queued', 'fingerprint' => $fingerprint,
                    'queued_at' => now()->toISOString()], JSON_THROW_ON_ERROR)]);
            if ($claimed !== 1) {
                return;
            }
            AnalyzeSupportTicket::dispatch($ticket->id, $fingerprint)->onConnection('mida_tickets')
                ->onQueue('mida-tickets')->afterCommit();
        } catch (Throwable $e) {
            // Queue failure must never undo ticket creation or invoke the model inline.
            Log::warning('MIDA ticket enqueue failed', ['ticket_id' => $ticket->id, 'type' => get_class($e)]);
            try {
                // Creation already alerted the existing managers. Mark their human
                // inbox visibly; do not execute a job, acquire cache locks or send
                // extra notifications synchronously when the queue is unavailable.
                $fallback = $this->failure('automatic.enqueue_failed');
                $query = SupportTicket::whereKey($ticket->id)
                    ->where('mida_automation->fingerprint', $fingerprint)->where('mida_automation->state', 'queued');
                foreach (['user_id', 'category', 'title', 'description', 'status', 'assigned_to',
                    'process_reference', 'proposal_id', 'real_estate_process_id', 'attachment_path'] as $field) {
                    $query->where($field, $ticket->getRawOriginal($field));
                }
                // Same provenance shape as process(); no comment is written on this path.
                $status = $ticket->getRawOriginal('status');
                DB::transaction(function () use ($query, $fingerprint, $fallback, $ticket, $status) {
                    $escalated = $query->toBase()->update(['mida_automation' => json_encode(['state' => 'escalated',
                        'fingerprint' => $fingerprint, 'reason' => 'service_failure', 'explanation' => $fallback['explanation'],
                        'provenance' => ['kind' => 'escalation', 'fingerprint' => $fingerprint, 'rule_id' => $fallback['rule_id'],
                            'classification' => $fallback['classification'], 'status_from' => $status, 'status_to' => $status,
                            'requires_human_review' => true, 'body_sha256' => null, 'verification_sha256' => null,
                            'manual_coverage' => null, 'reason' => $fallback['reason'], 'sources' => []],
                        'completed_at' => now()->toISOString(), 'notified' => true, 'author_informed' => false], JSON_THROW_ON_ERROR)]);
                    // LF-100391 Slice 2 (PR-2, Q6): a real escalation, alerted once; the store request's
                    // after-response push then creates the card (escalated_at opens the PR-1 gate). In one
                    // transaction: if the alert fails the ticket stays «queued» and the stale recovery
                    // escalates it 30 minutes on.
                    if ($escalated === 1) {
                        TicketEscalation::mark($ticket->id, TicketEscalation::MIDA_ENQUEUE_FAILED);
                        TicketEscalation::notifySupport($ticket);
                    }
                });
            } catch (Throwable $failure) {
                Log::warning('MIDA ticket fallback failed', ['ticket_id' => $ticket->id, 'type' => get_class($failure)]);
            }
        }
    }

    /** Returns busy for retry. Every terminal result is durable and idempotent. */
    public function process(int $id, string $fingerprint, bool $failed = false): string
    {
        if (! self::enabled()) {
            return 'done';
        }
        $lock = Cache::lock('mida-ticket-auto:'.$id, 600);
        if (! $lock->get()) {
            return 'busy';
        }
        try {
            $ticket = SupportTicket::find($id);
            if (! $ticket) {
                return 'done';
            }
            $audit = $ticket->mida_automation;
            if (($audit['fingerprint'] ?? null) !== $fingerprint || ($audit['state'] ?? '') === 'invalidated') {
                return 'done';
            }
            if (in_array($audit['state'] ?? '', ['answered', 'escalated'], true)) {
                $this->deliver($ticket);
                $this->cardIfEscalated($id);

                return 'done';
            }
            if (! $this->unchanged($ticket, $fingerprint)) {
                $this->invalidate($id, $fingerprint);

                return 'done';
            }
            $draft = $failed || ! config('services.mida.enabled')
                ? $this->failure($failed ? 'automatic.job_failed' : 'automatic.mida_disabled') : $this->suggestions->generateAutomatically($ticket);
            // Round 8 (Francisco): the verifier runs here, in the publish path, on the exact text
            // that would be published, also for a cached draft made before a flag change. The
            // hash it returns is checked again inside the publishing transaction.
            $verified = null;
            // Round 9 (R8-03): whatever produced the draft (a cache included), the ticket must
            // pass the current preflight before any verification or publication.
            if ($draft['status'] === 'suggested' && ($blocked = $this->suggestions->preflightEscalation($ticket)) !== null) {
                $draft = $blocked;
            }
            if ($draft['status'] === 'suggested' && config('mida_ticket_support.publish_answers')) {
                $verified = $this->suggestions->verifyForPublication($ticket, $draft);
                if ($verified === null) {
                    $draft = $this->suggestions->unconfirmed($ticket, $draft);
                }
            }
            $ticket->refresh();
            if (! self::enabled()) {
                return 'done';
            }
            if (! $this->unchanged($ticket, $fingerprint)) {
                $this->invalidate($id, $fingerprint);

                return 'done';
            }
            if (! $lock->isOwnedByCurrentProcess()) {
                return 'busy';
            }
            DB::transaction(function () use ($id, $fingerprint, $draft, $lock, $verified) {
                $ticket = SupportTicket::whereKey($id)->lockForUpdate()->first();
                if (! $ticket || ! self::enabled() || ! $lock->isOwnedByCurrentProcess()) {
                    return;
                }
                if (($ticket->mida_automation['state'] ?? null) !== 'queued'
                    || ! $this->unchanged($ticket, $fingerprint)) {
                    return;
                }
                // Revalidate source authorization/version immediately before any publication.
                if ($draft['status'] === 'suggested' && $this->suggestions->current($ticket) !== $draft) {
                    return;
                }
                $key = hash('sha256', 'mida-ticket:'.$id.':'.$fingerprint);
                // LF-100457 (29/10): a validated answer goes to the author, labelled automatic;
                // «Não resolveu» hands it to a human. With publish_answers off it stays a draft.
                $answer = $draft['status'] === 'suggested' && config('mida_ticket_support.publish_answers');
                if ($answer && ($verified === null
                    || ! hash_equals($verified, MidaTicketSuggestionService::verificationHash($draft)))) {
                    return;
                }
                // A true quote and the model's verdict do not prove semantic support or pt-PT.
                if ($draft['status'] === 'suggested' && ! $answer) {
                    $draft['reason'] = 'human_review_required';
                    $draft['explanation'] = MidaTicketSuggestionService::REASONS['human_review_required'];
                }
                $from = $ticket->status;
                $provenance = ['kind' => $answer ? 'answer' : 'escalation', 'fingerprint' => $fingerprint,
                    // A valid unpublished draft escalates only because publish_answers is off.
                    'rule_id' => $answer ? null : ($draft['status'] === 'suggested' ? 'automatic.publish_answers_off' : $draft['rule_id']), 'classification' => $draft['classification'],
                    'status_from' => $from, 'status_to' => $ticket->status,
                    'requires_human_review' => ! $answer,
                    'body_sha256' => $answer ? hash('sha256', $draft['body']) : null,
                    'verification_sha256' => $answer ? $verified : null,
                    'manual_coverage' => $answer ? ($draft['manual_coverage'] ?? 'full') : null,
                    'reason' => $answer ? null : $draft['reason'], 'sources' => array_map(fn ($s) => ['id' => $s['id'],
                        'slug' => $s['slug'], 'version' => $s['version']], $draft['sources'])];
                if ($answer || config('mida_ticket_support.inform_escalation')) {
                    $comment = new SupportTicketComment;
                    $comment->forceFill(['support_ticket_id' => $id, 'user_id' => null, 'mida_key' => $key,
                        'mida_provenance' => $provenance,
                        'body' => $answer ? $draft['body']
                            : 'O seu pedido necessita de análise pela equipa de suporte. A equipa irá continuar a análise.',
                        'status_from' => null, 'status_to' => null])->save();
                    if ($draft['status'] === 'suggested' && ! $answer) {
                        // Only our own static notice joined the conversation inside this locked transaction.
                        $draft['fingerprint'] = $this->suggestions->fingerprint($ticket, true);
                        $ticket->forceFill(['mida_suggestion' => $draft]);
                    }
                }
                if (! $answer) {
                    // LF-100391 Slice 2 (PR-2): a failure (job, model, verifier, Mida off) or Mida's own
                    // decision that a human must answer, a draft for review included.
                    TicketEscalation::mark($id, $draft['reason'] === 'service_failure'
                        ? TicketEscalation::MIDA_FAILURE : TicketEscalation::MIDA_ESCALATED);
                }
                $ticket->forceFill(['mida_automation' => ['state' => $answer ? 'answered' : 'escalated',
                    'fingerprint' => $fingerprint, 'reason' => $answer ? null : $draft['reason'],
                    'explanation' => $answer ? self::ANSWERED[$provenance['manual_coverage']] : $draft['explanation'],
                    'provenance' => $provenance, 'completed_at' => now()->toISOString(), 'notified' => false,
                    'author_informed' => $answer || (bool) config('mida_ticket_support.inform_escalation')]])->save();
            });
            $ticket->refresh();
            if (($ticket->mida_automation['state'] ?? '') === 'queued') {
                return 'busy';
            }
            $this->deliver($ticket);
            $this->cardIfEscalated($id);

            return 'done';
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }
            $ticket = SupportTicket::find($id);
            if ($ticket && ! $this->unchanged($ticket, $fingerprint)) {
                $this->invalidate($id, $fingerprint);

                return 'done';
            }

            return 'busy';
        } finally {
            $lock->release();
        }
    }

    /** LF-100391 Slice 2 (PR-2): the card of an escalated ticket, tried now; the sweep retries. */
    private function cardIfEscalated(int $id): void
    {
        $ticket = SupportTicket::find($id);
        if ($ticket?->escalated_at !== null) {
            TicketEscalation::pushCard($ticket);
        }
    }

    private function unchanged(SupportTicket $ticket, string $fingerprint): bool
    {
        return self::fingerprint($ticket) === $fingerprint && $ticket->author !== null
            && in_array($ticket->status, [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_REVIEW], true)
            && ! $ticket->comments()->exists();
    }

    private function invalidate(int $id, string $fingerprint): void
    {
        DB::transaction(function () use ($id, $fingerprint) {
            $ticket = SupportTicket::whereKey($id)->lockForUpdate()->first();
            if ($ticket && ($ticket->mida_automation['fingerprint'] ?? null) === $fingerprint) {
                $ticket->invalidateMidaAutomation();
                SupportTicket::whereKey($id)->toBase()->update(['mida_automation' => json_encode($ticket->mida_automation, JSON_THROW_ON_ERROR)]);
            }
        });
    }

    private function failure(string $rule, string $reason = 'service_failure'): array
    {
        return ['status' => 'escalate', 'classification' => 'unknown', 'reason' => $reason, 'rule_id' => $rule,
            'explanation' => MidaTicketSuggestionService::REASONS[$reason], 'body' => null, 'sources' => []];
    }

    /**
     * LF-100391 Slice 2 (PR-2): finishes the delivery of an escalation recorded by process()
     * whose alert never went out (the flag was turned off, or the alert kept failing until the
     * job gave up). Under the job's own lock, so it never races a running analysis; no Mida
     * call. True when the ticket was handled (or nothing was left to do).
     */
    public function deliverPendingEscalation(int $id): bool
    {
        $lock = Cache::lock('mida-ticket-auto:'.$id, 600);
        if (! $lock->get()) {
            return false;
        }
        try {
            $ticket = SupportTicket::find($id);
            if ($ticket && ($ticket->mida_automation['state'] ?? null) === 'escalated') {
                $this->deliver($ticket);
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    private function deliver(SupportTicket $ticket): void
    {
        DB::transaction(function () use ($ticket) {
            $ticket = SupportTicket::whereKey($ticket->id)->lockForUpdate()->first();
            if (! $ticket) {
                return;
            }
            $audit = $ticket->mida_automation;
            // LF-100391 Slice 2 (PR-2): an escalation already recorded is delivered whatever the flag
            // (the flag stops new Mida work, not the hand-off of work already done). Answers keep
            // the flag check as before.
            if (($audit['notified'] ?? false) || ! in_array($audit['state'] ?? '', ['answered', 'escalated'], true)
                || ($audit['state'] === 'answered' && ! self::enabled())) {
                return;
            }
            $key = $audit['fingerprint'];
            if ($audit['state'] === 'escalated') {
                TicketEscalation::notifySupport($ticket);
            }
            if ($audit['author_informed']) {
                SupportTicketReplyNotifier::notifyAuthor($ticket,
                    SupportTicketSiteAlertNotification::REPLY, null, false, $key);
            }
            // Notification failure throws; retry resumes here without another comment/model call.
            $audit['notified'] = true;
            SupportTicket::whereKey($ticket->id)->toBase()->update(['mida_automation' => json_encode($audit, JSON_THROW_ON_ERROR)]);
        });
    }
}
