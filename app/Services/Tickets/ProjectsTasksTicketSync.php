<?php

namespace App\Services\Tickets;

use App\Models\SupportTicket;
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
     * LF-100391 Slice 2 — the one gate for a card. A ticket created `on_escalation` gets a card
     * only once a human is needed; every other ticket (`immediate`, or NULL from before Slice 2)
     * behaves as before. A ticket that already has a card keeps being updated.
     */
    public static function allowsCard(SupportTicket $ticket): bool
    {
        return $ticket->projectstasks_card_mode !== SupportTicket::CARD_ON_ESCALATION
            || filled($ticket->projectstasks_task_id)
            || $ticket->escalated_at !== null
            || in_array($ticket->mida_automation['state'] ?? null, self::HUMAN_STATES, true);
    }

    /** allowsCard() in SQL, for the scheduled sweep. The two must stay identical. */
    public static function whereAllowsCard(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('projectstasks_card_mode')
            ->orWhere('projectstasks_card_mode', '!=', SupportTicket::CARD_ON_ESCALATION)
            ->orWhereNotNull('projectstasks_task_id')
            ->orWhereNotNull('escalated_at')
            ->orWhereIn('mida_automation->state', self::HUMAN_STATES));
    }

    /** Falta levar ao quadro o card ou o estado atual deste ticket? */
    public static function needsSync(SupportTicket $ticket): bool
    {
        return ! $ticket->projectstasks_task_id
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
        $event = ! $ticket->projectstasks_task_id && $ticket->status === SupportTicket::STATUS_OPEN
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
        if (! $response->successful() || ! is_string($taskId) || $taskId === '') {
            Log::warning('ProjectsTasks recusou o ticket', [
                'ticket_id' => $ticket->id,
                'status' => $response->status(),
                'error' => $response->json('error'),
            ]);

            return false;
        }

        // Só as colunas da sincronização, e sem mexer no updated_at: a lista
        // de tickets ordena pela última atividade de uma pessoa.
        SupportTicket::whereKey($ticket->id)->update([
            'projectstasks_task_id' => mb_substr($taskId, 0, 40),
            'projectstasks_synced_status' => $ticket->status,
            'projectstasks_synced_at' => now(),
        ]);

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
