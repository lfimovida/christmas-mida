<?php

namespace App\Services\Tickets;

use App\Models\SupportTicket;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * LF-100391 — leva um ticket ao quadro do ProjectsTasks
 * (`POST /api/ingest/tickets`, autenticado por um segredo partilhado).
 *
 * O que viaja é o MÍNIMO para a equipa técnica pegar no assunto: referência,
 * categoria, estado, o cargo do autor e o link de volta. Nenhum texto escrito
 * pelo autor — nem o título: o card vive num repositório git, de onde um dado
 * pessoal não se consegue apagar, e a retirada de consentimento RGPD
 * (anonymiseSupportTickets) só alcança a plataforma. O título do card é a
 * categoria; o título real lê-se no ticket, pelo link, com sessão iniciada.
 *
 * Nunca rebenta com quem chama: um quadro em baixo não pode impedir ninguém de
 * abrir um ticket. O ticket fica por sincronizar e o comando
 * `tickets:sync-projectstasks` (agendado) tenta outra vez.
 */
class ProjectsTasksTicketSync
{
    public const SOURCE = 'lf-seguros-web';

    public static function isConfigured(): bool
    {
        return filled(config('services.projectstasks.tickets_url'))
            && filled(config('services.projectstasks.tickets_secret'));
    }

    /**
     * LF-100391 Slice 2: Mida states that already mean a human must act (an escalation, a
     * failure, «Não resolvido», a draft for review, or a human edit of a queued ticket). From
     * PR-2 on, TicketEscalation also sets escalated_at for these.
     */
    private const HUMAN_STATES = ['escalated', 'invalidated'];

    /**
     * TRANSITIONAL fail-safe (review of 366f7d5a0, HIGH-1), until PR-4's stale-queue recovery:
     * a deferred ticket Mida never got to (the «queued» write failed, no worker, the flag turned
     * off, enqueue and fallback both failed) is allowed its card after this long, or at once
     * while the flag is off. It only allows the card: the Mida state, comments and
     * notifications are untouched, and a later Mida answer keeps the card.
     */
    public const FAILSAFE_MINUTES = 30;

    private const OPEN_STATUSES = [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_REVIEW];

    /**
     * The one definition of a card id the board confirmed: 1 to 40 characters (the column),
     * none of them whitespace (any Unicode space included) or a control/format/unassigned
     * character. Used when a reply is stored and when deciding whether a ticket has a card.
     */
    public static function validTaskId(mixed $taskId): bool
    {
        return is_string($taskId) && preg_match('/\A[^\p{C}\p{Z}\s]{1,40}\z/u', $taskId) === 1;
    }

    /** The card mode a new ticket of this category gets (set once, in store()). */
    public static function cardModeFor(string $category): string
    {
        // Slice 2 PR-3 removed the PR-1 interlock (TalkBawt #90) that made these `immediate` while
        // ProjectsTasks was configured: every hand-off to a human now sets escalated_at
        // (TicketEscalation). Removing it in code does not authorise turning automatic Mida
        // support and the ProjectsTasks sync on together (see .env.example).
        return MidaAutomaticTicketSupport::admits($category)
            ? SupportTicket::CARD_ON_ESCALATION : SupportTicket::CARD_IMMEDIATE;
    }

    /**
     * LF-100391 Slice 2 — the ONE eligibility rule for a card, in PHP only (the sweep's SQL is
     * just a wider prefilter, see whereMaySync()). Every ticket not created `on_escalation`
     * (exact value: `immediate`, NULL from before Slice 2, anything else) behaves as before. A
     * deferred ticket that already has a card keeps being updated. Otherwise it gets a NEW card
     * only while it is still open (a resolution or closure needs no card, review MEDIUM-4) and
     * once a human is needed: escalated_at, a Mida state that means a human, or the fail-safe.
     */
    public static function allowsCard(SupportTicket $ticket): bool
    {
        // Review of dcd549029 (MEDIUM-2): an anonymised ticket, in any card mode, gets no new card
        // and no further updates; a card confirmed before the anonymisation keeps its stored id.
        if ($ticket->isAnonymised()) {
            return false;
        }
        if ($ticket->projectstasks_card_mode !== SupportTicket::CARD_ON_ESCALATION
            || self::validTaskId($ticket->projectstasks_task_id)) {
            return true;
        }
        if (! in_array($ticket->status, self::OPEN_STATUSES, true)) {
            return false;
        }
        $state = $ticket->mida_automation['state'] ?? null;

        return $ticket->escalated_at !== null
            || in_array($state, self::HUMAN_STATES, true)
            || (($state === null || $state === 'queued')
                && (! MidaAutomaticTicketSupport::enabled() || self::olderThanFailsafe($ticket)));
    }

    /**
     * At least FAILSAFE_MINUTES of real time since creation (review MEDIUM-2). created_at holds
     * a wall-clock time in the app timezone with no offset; in the hour the clocks go back that
     * time names two instants, and the stored value cannot tell them apart. It is read as the
     * LATER of the instants it can name, so the fail-safe is never early (at worst one hour
     * late, for a ticket created in the first of the two repeated hours).
     */
    public static function olderThanFailsafe(SupportTicket $ticket): bool
    {
        $wall = $ticket->getRawOriginal('created_at');
        if (! is_string($wall) || ! preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $wall)) {
            return false;
        }

        // Elapsed seconds on the Unix clock, never wall-clock arithmetic.
        return self::latestInstant(substr($wall, 0, 19))->getTimestamp() <= now()->getTimestamp() - self::FAILSAFE_MINUTES * 60;
    }

    /** The latest real instant a «Y-m-d H:i:s» wall-clock time can name in the app timezone. */
    private static function latestInstant(string $wall): CarbonImmutable
    {
        $tz = new \DateTimeZone((string) config('app.timezone'));
        $asUtc = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $wall, 'UTC');
        // Review of 2ccf1f952 (MEDIUM-2): getTransitions() is false for fixed-offset zones (GMT,
        // +01:00); the zone's own offset at that moment is always a candidate.
        $transitions = $tz->getTransitions($asUtc->getTimestamp() - 2 * 86400, $asUtc->getTimestamp() + 2 * 86400) ?: [];
        $offsets = array_unique([$tz->getOffset($asUtc), ...array_column($transitions, 'offset')]);
        $latest = null;
        foreach ($offsets as $offset) {
            $instant = $asUtc->subSeconds($offset);
            if ($instant->setTimezone($tz)->format('Y-m-d H:i:s') === $wall && ($latest === null || $instant->gt($latest))) {
                $latest = $instant;
            }
        }

        // A time that does not exist (the hour skipped when the clocks go forward): PHP's reading.
        return $latest ?? CarbonImmutable::createFromFormat('Y-m-d H:i:s', $wall, $tz);
    }

    /**
     * The sweep's prefilter. It does NOT decide eligibility (allowsCard() does, under the lock)
     * and reads no JSON: it keeps every row that may need a sync (no plain-ASCII card id, no
     * confirmed status, or a different one) and leaves out only deferred tickets (exact mode)
     * with no card id that are no longer open, which allowsCard() can never allow. Any other
     * doubt keeps the row; push() then sends nothing for it.
     */
    public static function whereMaySync(Builder $query): Builder
    {
        $in = implode(', ', array_fill(0, count(self::OPEN_STATUSES), '?'));

        return $query->whereNotAnonymised()
            ->where(fn ($q) => $q->whereNull('projectstasks_task_id')
                ->orWhereRaw("`projectstasks_task_id` NOT REGEXP '^[A-Za-z0-9._:-]{1,40}$'")
                ->orWhereNull('projectstasks_synced_status')
                ->orWhereRaw('BINARY `projectstasks_synced_status` <> BINARY `status`'))
            ->whereNot(fn ($q) => $q
                // COALESCE: with a NULL mode the test is false, not NULL, so the row is kept.
                ->whereRaw('COALESCE(BINARY `projectstasks_card_mode` = ?, 0) = 1', [SupportTicket::CARD_ON_ESCALATION])
                ->whereNull('projectstasks_task_id')
                ->whereRaw("COALESCE(BINARY `status` NOT IN ({$in}), 0) = 1", self::OPEN_STATUSES));
    }

    /** Falta levar ao quadro o card ou o estado atual deste ticket? */
    public static function needsSync(SupportTicket $ticket): bool
    {
        return ! self::validTaskId($ticket->projectstasks_task_id)
            || $ticket->projectstasks_synced_status !== $ticket->status;
    }

    /**
     * Envia o que falta. Devolve true quando o quadro confirmou (ou quando não
     * havia nada a enviar), false quando ficou por enviar.
     *
     * Slice 2: one push per ticket at a time (the request's push and the sweep can overlap),
     * and the gate and needsSync() read the current row inside the lock, so a second push
     * sees the card the first one stored. Busy: false, the sweep tries again.
     */
    public static function push(SupportTicket $ticket): bool
    {
        if (! self::isConfigured()) {
            return false;
        }

        $lock = Cache::lock('projectstasks-ticket:'.$ticket->id, 60);
        if (! $lock->get()) {
            return false;
        }
        try {
            $ticket = SupportTicket::find($ticket->id);
            if (! $ticket || ! self::allowsCard($ticket) || ! self::needsSync($ticket)) {
                return true;
            }

            return self::send($ticket);
        } finally {
            $lock->release();
        }
    }

    private static function send(SupportTicket $ticket): bool
    {
        // Sem card, um ticket ainda aberto é um «created»; um que já mudou de
        // estado vai como «status_changed», que no quadro cria o card em falta
        // e aplica o estado de uma vez.
        $event = ! self::validTaskId($ticket->projectstasks_task_id) && $ticket->status === SupportTicket::STATUS_OPEN
            ? 'created'
            : 'status_changed';

        try {
            $response = Http::withToken((string) config('services.projectstasks.tickets_secret'))
                ->acceptJson()
                ->timeout(20)
                ->post((string) config('services.projectstasks.tickets_url'), self::payload($ticket, $event));
        } catch (\Throwable $e) {
            Log::warning('Ticket não enviado ao ProjectsTasks', [
                'ticket_id' => $ticket->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $taskId = $response->json('taskId');
        // Review MEDIUM-3: a 2xx without a valid id is not a confirmation; nothing is stored.
        if (! $response->successful() || ! self::validTaskId($taskId)) {
            Log::warning('ProjectsTasks recusou o ticket', [
                'ticket_id' => $ticket->id,
                'status' => $response->status(),
                'error' => $response->json('error'),
            ]);

            return false;
        }

        // Só as colunas da sincronização, e sem mexer no updated_at: a lista
        // de tickets ordena pela última atividade de uma pessoa.
        // Review of dcd549029 (MEDIUM-3): only while the ticket is not anonymised. An anonymisation
        // that committed while the request was out, or whose uncommitted update holds the row (this
        // UPDATE waits for it and then re-reads the committed row), leaves nothing stored here and
        // nothing to retry. The board may still have made that card: a request already sent cannot
        // be recalled (it carries no ticket text, see payload()).
        $stored = SupportTicket::whereKey($ticket->id)->whereNotAnonymised()->update([
            'projectstasks_task_id' => $taskId,
            'projectstasks_synced_status' => $ticket->status,
            'projectstasks_synced_at' => now(),
        ]);
        if ($stored !== 1) {
            Log::warning('ProjectsTasks confirmed a ticket anonymised meanwhile; not stored', ['ticket_id' => $ticket->id]);

            return false;
        }

        return true;
    }

    /** @return array<string, mixed> */
    public static function payload(SupportTicket $ticket, string $event): array
    {
        return [
            'source' => self::SOURCE,
            'project' => (string) config('services.projectstasks.tickets_project'),
            'event' => $event,
            'ticket' => [
                'id' => $ticket->id,
                'reference' => $ticket->reference(),
                // Texto neutro, nunca o título escrito pelo autor (ver acima).
                'title' => $ticket->categoryLabel(),
                'category' => $ticket->category,
                'category_label' => $ticket->categoryLabel(),
                'technical' => $ticket->isTechnical(),
                'kind' => $ticket->kind(),
                'status' => $ticket->status,
                'status_label' => $ticket->statusLabel(),
                'url' => route('tickets.show', $ticket->id),
                'author_role' => $ticket->author_role ?: 'Utilizador',
                'created_at' => $ticket->created_at?->toIso8601String(),
                'has_attachment' => (bool) $ticket->attachment_path,
            ],
        ];
    }
}
