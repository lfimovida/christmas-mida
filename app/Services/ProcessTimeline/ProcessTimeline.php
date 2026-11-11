<?php

namespace App\Services\ProcessTimeline;

use App\Models\ProcessEmail;
use App\Services\ProcessTimeline\Sources\ClientEmailSource;
use App\Services\ProcessTimeline\Sources\ClientReplySource;
use App\Services\ProcessTimeline\Sources\EmailSource;
use App\Services\ProcessTimeline\Sources\NoteSource;
use App\Services\ProcessTimeline\Sources\PlatformSource;
use App\Services\ProcessTimeline\Sources\PortalRobotSource;
use App\Services\ProcessTimeline\Sources\WhatsAppConsentSource;
use App\Services\ProcessTimeline\Sources\WhatsAppSource;

/**
 * A timeline única do processo (LF-100452): junta as fontes da comunicação num
 * só fio cronológico (mais recente primeiro), com filtros e cursor.
 *
 * Cada fonte autoriza-se a si (TimelineSource::allowed); uma fonte não
 * permitida não é consultada nem contada. Pedir `sources=email` sem acesso a
 * email dá uma página vazia, não um erro que revele que o email existe.
 *
 * Custo: por página, uma query por fonte permitida (limit+1 linhas) mais as
 * relações em lote (utilizadores, anexos, titulares) — nunca uma query por
 * item — e uma contagem por fonte para os filtros.
 */
final class ProcessTimeline
{
    public const MAX_LIMIT = 50;

    /** @return array<int, TimelineSource> */
    public static function sources(): array
    {
        return [new NoteSource(), new WhatsAppSource(), new EmailSource(), new ClientEmailSource(), new ClientReplySource(), new PlatformSource(), new PortalRobotSource(), new WhatsAppConsentSource()];
    }

    /**
     * LF-1469 (decisão 3): os filtros do ecrã — Tudo · Notas · WhatsApp ·
     * Emails · Automáticos — e as fontes de cada um. «Emails» = os fios da
     * caixa da gestora + os emails que uma pessoa enviou ao cliente + as
     * respostas do cliente pelo link. Um filtro aparece se o utilizador pode
     * ver pelo menos uma das suas fontes.
     *
     * @var array<string, array{label: string, sources: array<int, string>}>
     */
    public const CHIPS = [
        'note'     => ['label' => 'Notas', 'sources' => ['note']],
        // LF-1646: + the WhatsApp permission given/withdrawn (process history)
        'whatsapp' => ['label' => 'WhatsApp', 'sources' => ['whatsapp', 'whatsapp_consent']],
        'email'    => ['label' => 'Emails', 'sources' => ['email', 'client_email', 'client_reply']],
        // LF-1628: the portal robot's entry/exit rides with the automatic sends
        'platform' => ['label' => 'Automáticos', 'sources' => ['platform', 'portal_robot']],
    ];

    /** @return array<int, array{key: string, label: string, sources: array<int, string>}> os filtros visíveis para este utilizador */
    public static function chips(TimelineContext $c): array
    {
        $allowed = array_map(fn (TimelineSource $s) => $s->key(), self::allowedSources($c));
        $chips = [];
        foreach (self::CHIPS as $key => $chip) {
            $visible = array_values(array_intersect($chip['sources'], $allowed));
            if ($visible !== []) {
                $chips[] = ['key' => $key, 'label' => $chip['label'], 'sources' => $visible];
            }
        }

        return $chips;
    }

    /** @return array<int, TimelineSource> as fontes que este utilizador pode ver */
    public static function allowedSources(TimelineContext $c): array
    {
        return array_values(array_filter(self::sources(), fn (TimelineSource $s) => $s->allowed($c)));
    }

    /**
     * @return array{items: array<int,array>, next_cursor: ?string, counts: ?array<string,int>}
     */
    public static function page(TimelineContext $c, TimelineQuery $f): array
    {
        $allowed = self::allowedSources($c);
        $selected = $f->sources === []
            ? $allowed
            : array_values(array_filter($allowed, fn (TimelineSource $s) => in_array($s->key(), $f->sources, true)));

        $limit = max(1, min($f->limit, self::MAX_LIMIT));
        $items = [];
        foreach ($selected as $source) {
            foreach ($source->fetch($c, $f, $limit + 1) as $item) {
                $item['_rank'] = $source->rank();
                $items[] = $item;
            }
        }

        usort($items, fn ($a, $b) => [$b['_at']->getTimestamp(), $b['_rank'], $b['_id']] <=> [$a['_at']->getTimestamp(), $a['_rank'], $a['_id']]);

        // Os ficheiros do mesmo envio do titular juntam-se ANTES do corte (revisão
        // B do #575): uma entrada cortada a meio voltava na página seguinte com
        // o resto dos ficheiros. O cursor fica no ficheiro mais antigo do grupo.
        $items = self::groupReplies($items);
        $more = count($items) > $limit;
        $items = array_slice($items, 0, $limit);
        $items = self::linkNotes($items);
        $next = null;
        if ($more && $items) {
            $last = $items[count($items) - 1];
            $next = TimelineQuery::encodeCursor($last['_at']->format('Y-m-d H:i:s'), $last['_rank'], $last['_cursor_id'] ?? $last['_id']);
        }

        // As contagens dos filtros respeitam tudo MENOS a fonte escolhida: é o
        // que deixa ver quanto há em cada separador.
        // Só na primeira página: as seguintes não os mudam.
        $counts = null;
        if ($f->cursor === null) {
            $counts = [];
            $base = $f->withoutSources();
            foreach ($allowed as $source) {
                $counts[$source->key()] = $source->count($c, $base);
            }
        }

        return [
            'items'       => array_map(fn ($i) => array_diff_key($i, ['_at' => 1, '_id' => 1, '_rank' => 1, '_match' => 1, '_cursor_id' => 1]), $items),
            'next_cursor' => $next,
            'counts'      => $counts,
        ];
    }

    /**
     * Uma nota enviada por WhatsApp gera também uma mensagem WhatsApp com o
     * mesmo texto, do mesmo autor, segundos depois. Na mesma página mostram-se
     * UMA vez: a nota, com o estado da mensagem. (Corre depois do corte da
     * página, por isso o cursor não muda.)
     *
     * @param  array<int, array<string,mixed>>  $items
     */
    private static function linkNotes(array $items): array
    {
        $drop = [];
        foreach ($items as $note) {
            if ($note['source'] !== 'note' || empty($note['_match'])) {
                continue;
            }
            foreach ($items as $i => $wa) {
                if ($wa['source'] !== 'whatsapp' || isset($drop[$i]) || ($wa['_match'] ?? null) !== $note['_match']) {
                    continue;
                }
                $delay = $wa['_at']->getTimestamp() - $note['_at']->getTimestamp();
                if ($delay < 0 || $delay > 120) {
                    continue;
                }
                $drop[$i] = true;
                $key = array_search($note['key'], array_column($items, 'key'), true);
                $items[$key]['meta']['whatsapp'] = ['label' => $wa['status']['label'], 'tone' => $wa['status']['tone'], 'message_id' => $wa['id']];
                break;
            }
        }

        return array_values(array_diff_key($items, $drop));
    }

    /**
     * LF-1469: os ficheiros que o titular devolveu no MESMO envio (mesmo link,
     * mesmo segundo) mostram-se numa entrada só, com os documentos todos.
     * Corre ANTES do corte da página; `_cursor_id` guarda o id mais baixo do
     * grupo (o último na ordem), para a página seguinte começar depois dele.
     *
     * @param  array<int, array<string,mixed>>  $items
     */
    private static function groupReplies(array $items): array
    {
        $first = [];
        $drop = [];
        foreach ($items as $i => $item) {
            if ($item['source'] !== 'client_reply' || empty($item['_match'])) {
                continue;
            }
            $key = $item['_match'];
            if (! isset($first[$key])) {
                $first[$key] = $i;
                continue;
            }
            $keep = $first[$key];
            $items[$keep]['meta']['documents'] = array_merge($items[$keep]['meta']['documents'], $item['meta']['documents']);
            $items[$keep]['meta']['files_count'] += $item['meta']['files_count'];
            $items[$keep]['_cursor_id'] = min($items[$keep]['_cursor_id'] ?? $items[$keep]['_id'], $item['_id']);
            $drop[$i] = true;
        }

        return array_values(array_diff_key($items, $drop));
    }

    /** Os autores internos (id => nome) das fontes permitidas, para o filtro de pessoa. */
    public static function people(TimelineContext $c): array
    {
        $people = [];
        foreach (self::allowedSources($c) as $source) {
            $people += $source->people($c);
        }
        asort($people);

        return collect($people)->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->values()->all();
    }

    /**
     * Abrir o fio é ler (como o cartão do email): os emails recebidos NA CAIXA
     * do próprio utilizador que vieram nesta página passam a lidos. Devolve o
     * número de não lidos que fica, para o envelope do cabeçalho.
     */
    public static function markOwnEmailsRead(TimelineContext $c, array $items): ?int
    {
        $ids = [];
        foreach ($items as $item) {
            if ($item['source'] === 'email' && ($item['meta']['unread'] ?? false)) {
                $ids[] = $item['id'];
            }
        }
        if ($ids === []) {
            return null;
        }
        ProcessEmail::whereIn('id', $ids)->where('proposal_id', $c->proposal->id)
            ->where('user_id', $c->user->id)->whereNull('read_at')->update(['read_at' => now()]);

        return \App\Http\Controllers\ProcessEmailController::unreadCount($c->user);
    }
}
