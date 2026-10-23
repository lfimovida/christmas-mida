<?php

namespace App\Services\ProcessTimeline\Sources;

use App\Models\ProcessClientEmail;
use App\Models\ProcessClientEmailAttachment;
use App\Models\ProcessClientEmailLink;
use App\Services\ProcessTimeline\TimelineContext;
use App\Services\ProcessTimeline\TimelineQuery;
use App\Services\ProcessTimeline\TimelineSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * LF-1469 (decisão 4) — o documento assinado que o titular devolveu pelo link
 * «Responder com o documento assinado» (sem login, ProcessClientEmailReply-
 * Controller). Aparece em «Emails», recebido, ligado ao documento do
 * processo; a linha do histórico «respondeu ao email» continua onde estava.
 *
 * Uma linha por ficheiro devolvido; os ficheiros do mesmo envio (mesmo link,
 * mesmo segundo) juntam-se numa entrada depois do corte da página
 * (ProcessTimeline::groupReplies), como a nota e o seu WhatsApp.
 *
 * Acesso: o do detalhe, como o envio a que responde (ClientEmailSource). O
 * link para abrir o documento só para quem vê os documentos do processo.
 * Uma resposta não tem «pessoa» da equipa: com o filtro de pessoa, nada.
 */
final class ClientReplySource extends TimelineSource
{
    public function key(): string { return 'client_reply'; }
    public function label(): string { return 'Respostas do cliente'; }
    public function rank(): int { return 6; }

    public function allowed(TimelineContext $c): bool
    {
        return true;
    }

    protected function timeExpr(): string { return 'process_client_email_attachments.created_at'; }

    protected function idColumn(): string
    {
        return 'process_client_email_attachments.id';
    }

    /**
     * Uma entrada por envio do titular (mesmo link, mesmo segundo), como o
     * ProcessTimeline::groupReplies as mostra — a contagem do filtro conta
     * entradas, não ficheiros (revisão B do #575).
     */
    public function count(TimelineContext $c, TimelineQuery $f): int
    {
        $q = $this->filtered($c, $f)->toBase();
        $q->columns = null;

        return (int) $q->selectRaw('COUNT(DISTINCT COALESCE(process_client_email_attachments.process_client_email_link_id, 0), process_client_email_attachments.created_at) AS n')->value('n');
    }

    /**
     * Mais linhas do que a página: os ficheiros de um envio juntam-se ANTES do
     * corte (ProcessTimeline::page), e um envio tem até MAX_LINK_FILES.
     */
    public function fetch(TimelineContext $c, TimelineQuery $f, int $limit): array
    {
        return parent::fetch($c, $f, $limit + ProcessClientEmailLink::MAX_LINK_FILES);
    }

    protected function base(TimelineContext $c): Builder
    {
        return ProcessClientEmailAttachment::query()
            ->select('process_client_email_attachments.*')
            ->where('process_client_email_attachments.proposal_id', $c->proposal->id)
            ->where('process_client_email_attachments.source', ProcessClientEmailAttachment::SOURCE_REPLY);
    }

    protected function applyFilters(Builder $q, TimelineQuery $f): void
    {
        if ($f->direction === 'out' || $f->direction === 'internal' || $f->person !== null) {
            $q->whereRaw('1 = 0');
        }
        if ($f->search) {
            $q->where('process_client_email_attachments.original_name', 'like', self::like($f->search));
        }
    }

    protected function toItems(Collection $rows, TimelineContext $c): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $rows->load(['document', 'email']);
        $links = ProcessClientEmailLink::whereIn('id', $rows->pluck('process_client_email_link_id')->filter()->unique())->get()->keyBy('id');

        return $rows->map(function (ProcessClientEmailAttachment $a) use ($c, $links) {
            $link = $links->get($a->process_client_email_link_id);
            $email = $a->email;
            $purged = $a->purged_at !== null || ($email?->purged_at !== null) || ($a->document?->purged_at !== null);
            $doc = $a->document;
            $document = $doc ? [
                'id'            => $doc->id,
                'name'          => $purged ? 'Documento removido (RGPD)' : ($a->original_name ?: $doc->name),
                'review_status' => $doc->purged_at ? 'purged' : ($doc->review_status ?: 'pending'),
                'view_url'      => $c->canViewDocuments && ! $purged ? $doc->viewUrl() : null,
            ] : null;
            $who = $purged ? 'Titular' : ($link?->recipient_name ?: ($link?->recipient_email ?: 'Titular'));

            return $this->item($a->id, 'in', $a->created_at, [
                'author'  => ['name' => $who, 'role' => 'Cliente', 'kind' => 'client'],
                'title'   => 'Documento assinado devolvido' . ($email && ! $purged && $email->subject ? ' — resposta a «' . $email->subject . '»' : ''),
                'preview' => '',
                'body'    => '',
                'channel' => ['kind' => 'reply_link', 'label' => 'Pelo link de resposta do email (sem login)'],
                'meta'    => [
                    'client_email_id' => $email?->id,
                    'link_id'         => $link?->id,
                    'documents'       => $document && $c->canViewDocuments ? [$document] : [],
                    'files_count'     => 1,
                    'can_validate'    => $c->canViewDocuments && \App\Http\Controllers\ProcessClientEmailController::canManageLinks($c->user, $c->proposal),
                    // Para o texto «abre-o em Documentos do processo» (só a quem os vê).
                    'can_view_documents' => $c->canViewDocuments,
                    'purged'          => $purged,
                ],
                '_match'  => ($a->process_client_email_link_id ?? 0) . '@' . $a->created_at?->format('Y-m-d H:i:s'),
            ]);
        })->all();
    }
}
