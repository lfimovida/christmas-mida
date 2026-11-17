<?php

namespace App\Services\ProcessTimeline\Sources;

use App\Http\Controllers\ProcessEmailController;
use App\Models\Document;
use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Services\ProcessTimeline\TimelineContext;
use App\Services\ProcessTimeline\TimelineQuery;
use App\Services\ProcessTimeline\TimelineSource;
use App\Support\ProcessEmailAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * «Email do processo» (LF-100372, PR #450): os emails lidos/enviados pela caixa
 * da gestora. Acesso: ProcessEmailAccess::allows — a regra dos Bancos Mutuantes,
 * a mesma do cartão e das rotas de anexos. Quem não a cumpre não recebe nem
 * um email.
 */
final class EmailSource extends TimelineSource
{
    /** Teto do texto enviado por item; o resto abre-se no programa de email. */
    public const BODY_LIMIT = 20000;

    public function key(): string { return 'email'; }
    public function label(): string { return 'Emails'; }
    public function rank(): int { return 3; }

    public function allowed(TimelineContext $c): bool
    {
        return ProcessEmailAccess::allows($c->user, $c->proposal);
    }

    protected function timeExpr(): string { return 'COALESCE(process_emails.sent_at, process_emails.created_at)'; }

    protected function base(TimelineContext $c): Builder
    {
        // LF-1469: um «Enviar email» ao cliente que saiu pela caixa dela fica
        // também no fio dela (process_emails, com o Message-ID desse email).
        // Na timeline já aparece como UMA entrada do envio (ClientEmailSource):
        // a cópia aqui sai, para não o mostrar duas vezes. Só a cópia DELA —
        // enviada, na caixa de quem fez o envio (revisão A do #575): um email
        // recebido com um Message-ID forjado igual ao nosso nunca se esconde.
        return ProcessEmail::query()->where('process_emails.proposal_id', $c->proposal->id)
            ->where(fn ($w) => $w->where('process_emails.direction', '!=', ProcessEmail::DIRECTION_OUT)
                ->orWhere(fn ($own) => $own
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('process_client_email_links')
                        ->join('process_client_emails', 'process_client_emails.id', '=', 'process_client_email_links.process_client_email_id')
                        ->whereColumn('process_client_email_links.proposal_id', 'process_emails.proposal_id')
                        ->whereColumn('process_client_email_links.message_id', 'process_emails.message_id')
                        ->whereColumn('process_client_emails.user_id', 'process_emails.user_id'))
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('process_client_emails')
                        ->whereColumn('process_client_emails.proposal_id', 'process_emails.proposal_id')
                        ->whereColumn('process_client_emails.message_id', 'process_emails.message_id')
                        ->whereColumn('process_client_emails.user_id', 'process_emails.user_id'))));
    }

    protected function applyFilters(Builder $q, TimelineQuery $f): void
    {
        if ($f->direction === 'internal') {
            $q->whereRaw('1 = 0');
        } elseif ($f->direction !== null) {
            $q->where('process_emails.direction', $f->direction);
        }
        if ($f->person !== null) {
            // «Pessoa» é quem ESCREVEU: num email recebido o user_id é só a dona
            // da caixa onde chegou, e o email de um banco não é dela.
            $q->where('process_emails.direction', ProcessEmail::DIRECTION_OUT)->where('process_emails.user_id', $f->person);
        }
        if ($f->search) {
            $like = self::like($f->search);
            $q->where(fn ($w) => $w->where('process_emails.subject', 'like', $like)->orWhere('process_emails.body_text', 'like', $like));
        }
    }

    public function people(TimelineContext $c): array
    {
        return $this->base($c)->where('process_emails.direction', ProcessEmail::DIRECTION_OUT)
            ->join('users', 'users.id', '=', 'process_emails.user_id')
            ->distinct()->pluck('users.name', 'users.id')->all();
    }

    protected function toItems(Collection $rows, TimelineContext $c): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $rows->load('attachments');
        $owners = \App\Models\User::whereIn('id', $rows->pluck('user_id')->unique())->pluck('name', 'id');
        $liveDocs = Document::whereIn('id', $rows->flatMap->attachments->pluck('document_id')->filter()->unique())->pluck('id')->flip();
        $withdrawn = $c->withdrawn();

        return $rows->map(function (ProcessEmail $e) use ($c, $owners, $liveDocs, $withdrawn) {
            $inbound = $e->direction === ProcessEmail::DIRECTION_IN;
            $purged = $e->purged_at !== null;
            $body = $purged || $e->truncated ? '' : (string) $e->body_text;
            $bodyCut = mb_strlen($body) > self::BODY_LIMIT;
            $from = $e->from_name ? $e->from_name . ' <' . $e->from_email . '>' : (string) $e->from_email;

            return $this->item($e->id, $inbound ? 'in' : 'out', $e->sent_at ?? $e->created_at, [
                'author' => [
                    'name' => $inbound ? ($from ?: 'Remetente desconhecido') : ($owners[$e->user_id] ?? 'Equipa'),
                    'role' => $inbound ? ($e->bank_name ? 'Banco' : 'Externo') : 'Equipa',
                    'kind' => $inbound ? ($e->bank_name ? 'bank' : 'client') : 'staff',
                ],
                'title'      => $e->subject ?: '(sem assunto)',
                'channel'    => $inbound
                    ? ['kind' => 'mailbox', 'label' => 'Recebido na caixa de email de ' . ($owners[$e->user_id] ?? 'uma gestora')]
                    : ['kind' => 'mailbox', 'label' => 'Pela caixa de email de ' . ($owners[$e->user_id] ?? 'uma gestora') . ($e->from_email ? ' (' . $e->from_email . ')' : '')],
                'preview'    => self::preview($body),
                'body'       => $bodyCut ? mb_substr($body, 0, self::BODY_LIMIT) : $body,
                'recipients' => collect($e->to ?? [])->pluck('email')->all(),
                'attachments' => $e->attachments->map(fn (ProcessEmailAttachment $a) => ProcessEmailController::attachmentPayload($c->proposal, $a, $withdrawn, $liveDocs->has($a->document_id)))->values()->all(),
                'meta' => [
                    'from_email'   => $e->from_email,
                    'cc'           => collect($e->cc ?? [])->pluck('email')->all(),
                    'bank_name'    => $e->bank_name,
                    'mailbox_of'   => $owners[$e->user_id] ?? null,
                    'matched_by'   => $e->matched_by,
                    'purged'       => $purged,
                    'truncated'    => (bool) $e->truncated,
                    'body_cut'     => $bodyCut,
                    'can_reply'    => ! $withdrawn && ! $purged,
                    'unread'       => $inbound && $e->read_at === null && (int) $e->user_id === (int) $c->user->id,
                ],
            ]);
        })->all();
    }
}
