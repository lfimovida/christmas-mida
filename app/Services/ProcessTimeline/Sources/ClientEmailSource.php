<?php

namespace App\Services\ProcessTimeline\Sources;

use App\Http\Controllers\ProcessClientEmailController;
use App\Http\Controllers\ProcessManagementController;
use App\Models\ProcessClientEmail;
use App\Services\ProcessTimeline\TimelineContext;
use App\Services\ProcessTimeline\TimelineQuery;
use App\Services\ProcessTimeline\TimelineSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * LF-1469 — os emails que uma PESSOA enviou ao cliente pelo «Enviar email»
 * (process_client_emails, #535/LF-1459): uma entrada por envio (não uma por
 * destinatário, como em «Automáticos»), com quem enviou, por onde saiu (a
 * caixa dela ou a plataforma em nome de alguém) e, por titular, o estado do
 * link de resposta e o que ele devolveu.
 *
 * Acesso: o do detalhe, o mesmo que estes envios já tinham quando apareciam
 * em «Enviados pela plataforma» (PlatformSource::allowed) — mas com o que
 * esse cartão mostrava: quem não escreve ao cliente (canWriteToClient, a
 * guarda do compositor; p.ex. o OperationsDirector, que leva 403 no estado do
 * compositor) recebe só a pré-visualização de 200 caracteres (a do
 * body_preview de «Emails enviados»), nunca o texto inteiro nem o erro do
 * SMTP (pode citar o endereço do cliente), e a pesquisa só lhe procura no
 * assunto. Os anexos e os documentos devolvidos só para quem vê os
 * documentos do processo (ProcessClientEmailController::emailPayload).
 */
final class ClientEmailSource extends TimelineSource
{
    public function key(): string { return 'client_email'; }
    public function label(): string { return 'Emails ao cliente'; }
    public function rank(): int { return 5; }

    /** Quem pergunta pode ler o texto inteiro (fixado em base(), antes dos filtros). */
    private bool $full = false;

    public function allowed(TimelineContext $c): bool
    {
        return true;
    }

    protected function timeExpr(): string { return 'COALESCE(process_client_emails.sent_at, process_client_emails.created_at)'; }

    protected function base(TimelineContext $c): Builder
    {
        // «sending» é um envio a decorrer (ou interrompido a meio): ainda não é
        // um facto a mostrar. Os que falharam por inteiro ficam, a vermelho.
        $this->full = $c->canWriteToClient;

        return ProcessClientEmail::query()->where('process_client_emails.proposal_id', $c->proposal->id)
            ->whereIn('process_client_emails.status', [ProcessClientEmail::STATUS_SENT, ProcessClientEmail::STATUS_FAILED]);
    }

    protected function applyFilters(Builder $q, TimelineQuery $f): void
    {
        if ($f->direction === 'in' || $f->direction === 'internal') {
            $q->whereRaw('1 = 0');
        }
        if ($f->person !== null) {
            $q->where('process_client_emails.user_id', $f->person);
        }
        if ($f->search) {
            $like = self::like($f->search);
            // Sem o texto inteiro, a pesquisa não o pode adivinhar.
            $q->where(fn ($w) => $this->full
                ? $w->where('process_client_emails.subject', 'like', $like)->orWhere('process_client_emails.body', 'like', $like)
                : $w->where('process_client_emails.subject', 'like', $like));
        }
    }

    public function people(TimelineContext $c): array
    {
        return $this->base($c)->join('users', 'users.id', '=', 'process_client_emails.user_id')
            ->distinct()->pluck('users.name', 'users.id')->all();
    }

    /** Por onde saiu, dito por extenso (decisão 5). */
    public static function channel(ProcessClientEmail $e): array
    {
        $from = $e->sent_from_name ? $e->sent_from_name . ($e->sent_from ? ' (' . $e->sent_from . ')' : '') : (string) $e->sent_from;

        $channel = match ($e->sent_via) {
            ProcessClientEmail::VIA_MAILBOX  => ['kind' => 'mailbox', 'label' => 'Pela caixa de email de ' . ($from ?: 'quem enviou')],
            ProcessClientEmail::VIA_PLATFORM => ['kind' => 'platform', 'label' => 'Pela plataforma' . ($from ? ', em nome de ' . $from : '')],
            default                          => ['kind' => 'platform', 'label' => 'Pela plataforma'],
        };
        // LF-1469 (ronda 4): o «Enviar email» também escreve aos bancos do processo.
        $banks = collect($e->recipients ?? [])->where('kind', 'bank')->pluck('name')->filter()->values()->all();
        if ($banks !== []) {
            $channel['label'] .= ' — ao banco ' . implode(' e ao banco ', $banks);
            $channel['banks'] = $banks;
        }

        return $channel;
    }

    protected function toItems(Collection $rows, TimelineContext $c): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $rows->load(['attachments.document', 'sender', 'links']);
        $canValidate = $c->canViewDocuments && ProcessClientEmailController::canManageLinks($c->user, $c->proposal);
        $withdrawn = $c->withdrawn();

        return $rows->map(function (ProcessClientEmail $e) use ($c, $canValidate, $withdrawn) {
            $purged = $e->purged_at !== null;
            $failed = $e->status === ProcessClientEmail::STATUS_FAILED;
            $payload = ProcessClientEmailController::emailPayload($e, $c->proposal, $c->canViewDocuments, $canValidate);
            $full = $c->canWriteToClient;
            $body = $purged ? '' : ($full ? (string) $e->body : (string) ProcessManagementController::emailBodyPreview($e->body, 200));
            $failedLinks = $e->links->where('status', \App\Models\ProcessClientEmailLink::STATUS_FAILED)->count();

            return $this->item($e->id, 'out', $e->sent_at ?? $e->created_at, [
                'author'     => ['name' => $e->sender?->name ?? 'Utilizador removido', 'role' => 'Equipa', 'kind' => 'staff'],
                'title'      => $purged ? 'Conteúdo removido (RGPD)' : ($e->subject ?: '(sem assunto)'),
                'preview'    => self::preview($body),
                'body'       => $body,
                'recipients' => $purged ? [] : $payload['to'],
                'channel'    => self::channel($e),
                'status'     => $failed
                    ? ['key' => 'failed', 'label' => 'Falhou', 'tone' => 'danger']
                    : ($failedLinks > 0 ? ['key' => 'partial', 'label' => 'Não saiu para todos', 'tone' => 'danger'] : null),
                'meta'       => [
                    'subject'           => $purged ? null : $e->subject,
                    'purged'            => $purged,
                    'error'             => $failed && ! $purged && $full ? $e->error : null,
                    'attachment_names'  => $payload['attachments'],
                    'attachments_count' => $payload['attachments_count'],
                    'links'             => $payload['links'],
                    'can_validate'      => $canValidate,
                    'can_reply'         => $full && ! $withdrawn && ! $purged,
                ],
            ]);
        })->all();
    }
}
