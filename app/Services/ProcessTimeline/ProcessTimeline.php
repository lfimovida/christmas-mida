<?php

namespace App\Services\ProcessTimeline;

use App\Models\ProcessEmail;
use App\Services\ProcessTimeline\Sources\EmailSource;
use App\Services\ProcessTimeline\Sources\NoteSource;
use App\Services\ProcessTimeline\Sources\PlatformSource;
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
        return [new NoteSource(), new WhatsAppSource(), new EmailSource(), new PlatformSource()];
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

        $more = count($items) > $limit;
        $items = array_slice($items, 0, $limit);
        $items = self::linkNotes($items);
        $next = null;
        if ($more && $items) {
            $last = $items[count($items) - 1];
            $next = TimelineQuery::encodeCursor($last['_at']->format('Y-m-d H:i:s'), $last['_rank'], $last['_id']);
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
            'items'       => array_map(fn ($i) => array_diff_key($i, ['_at' => 1, '_id' => 1, '_rank' => 1, '_match' => 1]), $items),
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
