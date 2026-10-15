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
    public function __construct(private MidaTicketSuggestionService $suggestions) {}

    public static function enabled(): bool
    {
        return (bool) config('mida_ticket_support.enabled', false);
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
        if (! self::enabled()) {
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
                $fallback = $this->failure();
                $query = SupportTicket::whereKey($ticket->id)
                    ->where('mida_automation->fingerprint', $fingerprint)->where('mida_automation->state', 'queued');
                foreach (['user_id', 'category', 'title', 'description', 'status', 'assigned_to',
                    'process_reference', 'proposal_id', 'real_estate_process_id', 'attachment_path'] as $field) {
                    $query->where($field, $ticket->getRawOriginal($field));
                }
                $query->toBase()->update(['mida_automation' => json_encode(['state' => 'escalated',
                    'fingerprint' => $fingerprint, 'reason' => 'service_failure', 'explanation' => $fallback['explanation'],
                    'completed_at' => now()->toISOString(), 'notified' => true, 'author_informed' => false], JSON_THROW_ON_ERROR)]);
            } catch (Throwable $failure) {
                Log::warning('MIDA ticket fallback failed', ['ticket_id' => $ticket->id, 'type' => get_class($failure)]);
            }
        }
    }

    /** Same complete request + approved live source version; confidence alone never qualifies. */
    public static function matchingRule(SupportTicket $ticket, ?array $draft = null): ?array
    {
        $question = self::normalize($ticket->title.' '.$ticket->description);
        foreach ((array) config('mida_ticket_support.rules', []) as $rule) {
            if (! is_array($rule) || ($rule['language'] ?? null) !== 'pt-PT' || empty($rule['id'])
                || ! in_array($ticket->category, $rule['categories'] ?? [], true)
                || ! in_array($ticket->category, ['duvida', 'tecnico', 'problema_plataforma'], true)
                || ! in_array($question, array_map([self::class, 'normalize'], $rule['questions'] ?? []), true)
                || ! preg_match('/^[a-f0-9]{64}$/', $rule['article_sha256'] ?? '')) {
                continue;
            }
            if ($draft !== null) {
                if (($draft['status'] ?? '') !== 'suggested' || ($draft['classification'] ?? '') !== 'how_to') {
                    continue;
                }
                $source = collect($draft['sources'])->firstWhere('id', $draft['selected_source_id']);
                if (! $source || $source['slug'] !== ($rule['article_slug'] ?? null)
                    || ! hash_equals($rule['article_sha256'], hash('sha256', $source['content']))) {
                    continue;
                }
            }

            return $rule;
        }

        return null;
    }

    private static function normalize(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text)), 'UTF-8');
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

                return 'done';
            }
            if (! $this->unchanged($ticket, $fingerprint)) {
                $this->invalidate($id, $fingerprint);

                return 'done';
            }
            $draft = $failed || ! config('services.mida.enabled')
                ? $this->failure() : $this->suggestions->generateAutomatically($ticket);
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
            $rule = $draft['status'] === 'suggested' ? self::matchingRule($ticket, $draft) : null;
            if ($draft['status'] === 'suggested' && ! $rule) {
                $draft = $this->failure('automatic_ineligible');
            }
            DB::transaction(function () use ($id, $fingerprint, $draft, $rule, $lock) {
                $ticket = SupportTicket::whereKey($id)->lockForUpdate()->first();
                if (! $ticket || ! self::enabled() || ! $lock->isOwnedByCurrentProcess()) {
                    return;
                }
                if (($ticket->mida_automation['state'] ?? null) !== 'queued'
                    || ! $this->unchanged($ticket, $fingerprint)) {
                    return;
                }
                // Revalidate source authorization/version immediately before any publication.
                if ($draft['status'] === 'suggested' && ($this->suggestions->current($ticket) !== $draft
                    || ! self::matchingRule($ticket, $draft))) {
                    return;
                }
                $key = hash('sha256', 'mida-ticket:'.$id.':'.$fingerprint);
                $answer = $draft['status'] === 'suggested';
                $from = $ticket->status;
                if (! $answer && $from === SupportTicket::STATUS_OPEN) {
                    $ticket->status = SupportTicket::STATUS_IN_REVIEW;
                }
                $provenance = ['kind' => $answer ? 'answer' : 'escalation', 'fingerprint' => $fingerprint,
                    'rule_id' => $rule['id'] ?? null, 'classification' => $draft['classification'],
                    'status_from' => $from, 'status_to' => $ticket->status,
                    'requires_human_review' => ! $answer,
                    'body_sha256' => $answer ? hash('sha256', $draft['body']) : null,
                    'reason' => $draft['reason'], 'sources' => array_map(fn ($s) => ['id' => $s['id'],
                        'slug' => $s['slug'], 'version' => $s['version']], $draft['sources'])];
                if ($answer || config('mida_ticket_support.inform_escalation')) {
                    $comment = new SupportTicketComment;
                    $comment->forceFill(['support_ticket_id' => $id, 'user_id' => null, 'mida_key' => $key,
                        'mida_provenance' => $provenance, 'body' => $answer ? $draft['body']
                            : 'O seu pedido necessita de análise pela equipa de suporte. A equipa irá continuar a análise.',
                        'status_from' => ! $answer && $from !== $ticket->status ? $from : null,
                        'status_to' => ! $answer && $from !== $ticket->status ? $ticket->status : null])->save();
                }
                $ticket->forceFill(['mida_automation' => ['state' => $answer ? 'answered' : 'escalated',
                    'fingerprint' => $fingerprint, 'reason' => $draft['reason'], 'explanation' => $answer
                        ? 'A MIDA publicou uma orientação fundamentada numa fonte autorizada e numa regra revista.' : $draft['explanation'],
                    'provenance' => $provenance, 'completed_at' => now()->toISOString(), 'notified' => false,
                    'author_informed' => $answer || (bool) config('mida_ticket_support.inform_escalation')]])->save();
            });
            $ticket->refresh();
            if (($ticket->mida_automation['state'] ?? '') === 'queued') {
                return 'busy';
            }
            $this->deliver($ticket);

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

    private function failure(string $reason = 'service_failure'): array
    {
        return ['status' => 'escalate', 'classification' => 'unknown', 'reason' => $reason,
            'explanation' => MidaTicketSuggestionService::REASONS[$reason], 'body' => null, 'sources' => []];
    }

    private function deliver(SupportTicket $ticket): void
    {
        DB::transaction(function () use ($ticket) {
            $ticket = SupportTicket::whereKey($ticket->id)->lockForUpdate()->first();
            if (! $ticket) {
                return;
            }
            $audit = $ticket->mida_automation;
            if (! self::enabled() || ($audit['notified'] ?? false)
                || ! in_array($audit['state'] ?? '', ['answered', 'escalated'], true)) {
                return;
            }
            $key = $audit['fingerprint'];
            if ($audit['state'] === 'escalated') {
                SupportTicketReplyNotifier::notifySupport($ticket, $key);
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
