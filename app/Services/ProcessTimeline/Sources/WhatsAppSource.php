<?php

namespace App\Services\ProcessTimeline\Sources;

use App\Http\Controllers\ProcessManagementController;
use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\EmailNotificationType;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppService;
use App\Services\ProcessTimeline\TimelineContext;
use App\Services\ProcessTimeline\TimelineQuery;
use App\Services\ProcessTimeline\TimelineSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A conversa WhatsApp do processo (LF-152, ficheiros LF-100371). Acesso: o do
 * detalhe, com as MESMAS reduções do cartão antigo — coordenadores sem o
 * telefone nem o nome do titular, ligações dos modelos de saída escondidas, e
 * o ficheiro só para quem vê os documentos do processo.
 */
final class WhatsAppSource extends TimelineSource
{
    public function key(): string { return 'whatsapp'; }
    public function label(): string { return 'WhatsApp'; }
    public function rank(): int { return 2; }

    public function allowed(TimelineContext $c): bool
    {
        return true;
    }

    protected function timeExpr(): string { return 'whatsapp_messages.created_at'; }

    protected function base(TimelineContext $c): Builder
    {
        return WhatsAppMessage::query()->where('whatsapp_messages.proposal_id', $c->proposal->id);
    }

    protected function applyFilters(Builder $q, TimelineQuery $f): void
    {
        if ($f->direction === 'internal') {
            $q->whereRaw('1 = 0');
        } elseif ($f->direction !== null) {
            $q->where('whatsapp_messages.direction', $f->direction === 'in' ? 'inbound' : 'outbound');
        }
        if ($f->person !== null) {
            $q->where('whatsapp_messages.user_id', $f->person);
        }
        if ($f->search) {
            // A classe de caracteres é a de \S do PHP (withoutLinks), escrita por
            // extenso: [:space:] do MariaDB também apanha o espaço duro e outros
            // espaços Unicode que o PHP não considera.
            // O texto que se pesquisa é o que se MOSTRA: nas mensagens de saída
            // as ligações (RGPD, carregamento de documentos) saem do ecrã por
            // withoutLinks, e pesquisar o texto cru + a contagem do separador
            // dava um oráculo para as adivinhar caracter a caracter.
            $like = self::like($f->search);
            $q->where(fn ($w) => $w
                ->where(fn ($in) => $in->where('whatsapp_messages.direction', 'inbound')->where('whatsapp_messages.body', 'like', $like))
                ->orWhere(fn ($out) => $out->where('whatsapp_messages.direction', '!=', 'inbound')
                    ->whereRaw("REGEXP_REPLACE(whatsapp_messages.body, 'https?://[^ \t\r\n\f\v]+', '[ligação]') LIKE ?", [$like])));
        }
    }

    public function people(TimelineContext $c): array
    {
        return $this->base($c)->join('users', 'users.id', '=', 'whatsapp_messages.user_id')
            ->distinct()->pluck('users.name', 'users.id')->all();
    }

    protected function toItems(Collection $rows, TimelineContext $c): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $typeNames = EmailNotificationType::whereIn('key', $rows->pluck('type_key')->filter()->unique())->pluck('name', 'key');
        $holders = AccountHolder::whereIn('id', $rows->pluck('account_holder_id')->filter()->unique())->get()->keyBy('id');
        // LF-1494: «Sócio-gerente N» on a company process, «1.º/2.º titular» otherwise.
        $holderLabelMap = \App\Support\HolderLabel::map(\App\Models\FundingProposal::where('proposal_id', $c->proposal->id)->first());
        $users = \App\Models\User::whereIn('id', $rows->pluck('user_id')->filter()->unique())->pluck('name', 'id');
        $liveSaved = Document::with('fundingRequiredDocument:id,title')
            ->whereIn('id', $rows->pluck('media_document_id')->filter()->unique())
            ->get(['id', 'funding_required_document_id', 'account_holder_id'])->keyBy('id');
        $holderLabels = $liveSaved->isNotEmpty() ? ProcessManagementController::documentHolderLabels($c->proposal) : [];

        $statusLabels = [
            'queued' => ['Em fila', 'neutral'], 'sent' => ['Enviado', 'info'], 'delivered' => ['Entregue', 'ok'],
            'read' => ['Lido', 'ok'], 'failed' => ['Falhou', 'danger'],
            'not_sent_test' => ['Não enviado (ambiente de testes)', 'neutral'],
        ];

        return $rows->map(function (WhatsAppMessage $m) use ($c, $typeNames, $holders, $users, $liveSaved, $holderLabels, $statusLabels, $holderLabelMap) {
            $inbound = $m->direction === 'inbound';
            $holder = $holders->get($m->account_holder_id);
            $who = $holder ? ($holderLabelMap[$holder->id] ?? ($holder->first_holder ? '1.º titular' : '2.º titular')) : null;
            // Coordenadores: nem telefone nem nome do titular (como no cartão antigo).
            $name = $inbound
                ? ($who ?: 'Cliente')
                : ($users[$m->user_id] ?? 'Plataforma');
            $body = $inbound ? $m->body : ProcessManagementController::withoutLinks($m->body);
            $media = $m->media_type
                ? ProcessManagementController::whatsappMediaPayload($m, $c->proposal, $c->canViewDocuments, $c->canSaveMedia, $liveSaved->get($m->media_document_id), $holderLabels)
                : null;
            [$statusLabel, $tone] = $statusLabels[$m->status] ?? $statusLabels['queued'];
            $template = $m->type_key === 'manual_reply' ? 'Resposta manual' : ($m->type_key ? ($typeNames[$m->type_key] ?? $m->type_key) : null);

            $item = $this->item($m->id, $inbound ? 'in' : 'out', $m->created_at, [
                'author' => [
                    'name' => $c->isCoordinator || ! $holder?->name || ! $inbound ? $name : $name . ' · ' . $holder->name,
                    'role' => $inbound ? 'Cliente' : ($m->user_id ? 'Equipa' : 'Automático'),
                    'kind' => $inbound ? 'client' : ($m->user_id ? 'staff' : 'system'),
                ],
                'title'   => $inbound ? 'Mensagem do cliente' : ($template ?: 'Mensagem enviada'),
                'channel' => ['kind' => 'whatsapp', 'label' => $inbound ? 'Recebido por WhatsApp' : ($m->user_id ? 'Por WhatsApp, pelo número da plataforma' : 'Por WhatsApp, automático')],
                'preview' => $body ? self::preview($body) : ($media ? 'Ficheiro' : ($inbound ? 'Mensagem sem texto' : 'Modelo: ' . ($template ?: ''))),
                'body'    => (string) $body,
                'status'  => $inbound ? null : ['key' => $m->status, 'label' => $statusLabel, 'tone' => $tone],
                'meta'    => [
                    'phone'     => $c->isCoordinator ? 'N/A' : $m->phone,
                    'media'     => $media,
                    'automatic' => ! $inbound && ! $m->user_id,
                    // «(para 1.º titular · nome)» das mensagens de saída; o nome
                    // do titular não vai a coordenadores (como no cartão antigo).
                    'to_holder' => ! $inbound && $who
                        ? trim($who . (! $c->isCoordinator && $holder?->name ? ' · ' . $holder->name : ''))
                        : null,
                ],
            ]);
            // Para ligar a mensagem à nota que a originou (ProcessTimeline::linkNotes).
            $item['_match'] = ! $inbound && $m->type_key === WhatsAppService::MANUAL_REPLY_TYPE && $m->user_id && $m->body
                ? sha1($m->user_id . '|' . trim($m->body)) : null;

            return $item;
        })->all();
    }
}
