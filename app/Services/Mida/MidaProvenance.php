<?php

namespace App\Services\Mida;

use App\Models\Lead;
use App\Models\MidaConversation;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** Partition source records before generation; model output never chooses its own provenance. */
final class MidaProvenance
{
    /** A role change must not transfer a previously authorised private context. */
    public static function roleFingerprint(User $user): string
    {
        return hash('sha256', $user->getRoleNames()->sort()->values()->toJson());
    }

    /** Only source contracts that can be revalidated and erased may feed a turn. */
    public static function supportsTool(string $tool): bool
    {
        return MidaToolRegistry::isKnownTool($tool);
    }

    public static function unavailableResult(): array
    {
        $notice = 'Esta consulta está temporariamente indisponível na MIDA até existir proveniência e expurgo verificáveis. Consulte a página da plataforma autorizada para o seu cargo.';

        return ['ok' => false, 'content' => json_encode(['error' => $notice], JSON_UNESCAPED_UNICODE), 'privacy_notice' => $notice];
    }

    /** Mixed tracked/untracked collections must never be silently called general. */
    public static function constrainResult(string $tool, #[SensitiveParameter] array $result): array
    {
        if (! ($result['ok'] ?? false) || ! in_array($tool, ['list_leads', 'list_notifications'], true)) {
            return $result;
        }
        $decoded = json_decode($result['content'], true);
        foreach ($decoded[$tool === 'list_leads' ? 'leads' : 'notifications'] ?? [] as $row) {
            $processId = $tool === 'list_leads'
                ? (int) ($result['process_links'][$row['id'] ?? 0] ?? 0)
                : self::notificationProcess($row);
            if (($processId < 1 || ! array_key_exists($processId, $result['process_versions'] ?? [])) && empty($result['tool_evidence'])) {
                return self::unavailableResult();
            }
        }

        return $result;
    }

    public static function toolSources(string $tool, #[SensitiveParameter] array $args, #[SensitiveParameter] array $result): array
    {
        if (! ($result['ok'] ?? false)) {
            return [];
        }
        $decoded = json_decode($result['content'], true);
        $ids = MidaToolRegistry::proposalsTouched($tool, $args, $result);
        $collection = match ($tool) {
            'list_processes' => 'processes',
            'list_leads' => 'leads',
            'list_notifications' => 'notifications',
            default => null,
        };
        if ($collection === null) {
            if (count($ids) > 1) {
                throw new \RuntimeException('Não foi possível separar os dados dos processos nesta resposta.');
            }
            if ($ids === [] && empty($result['tool_evidence']) && ! in_array($tool, ['get_current_user', 'navigate_platform', 'open_page', 'browser_fetch_policy_documents', 'browser_fetch_site_documents', 'search_product_docs', 'search_user_manual', 'search_dre', 'search_asf', 'search_bdp', 'search_impic', 'get_process_pipeline_counts', 'get_leads_pipeline_counts'], true)) {
                return [];
            }

            $display = match ($tool) {
                'get_process' => self::rowDisplay([$decoded['number'] ?? null, $decoded['stage'] ?? null, $decoded['priority_label'] ?? $decoded['priority'] ?? null]),
                'get_current_user' => self::rowDisplay([$decoded['name'] ?? null]),
                default => '',
            };

            return [['proposal_id' => $ids[0] ?? null, 'content' => $result['content'], 'display' => $display]
                + ($tool === 'get_process_email_context' ? ['email_dependencies' => $result['email_dependencies'] ?? [], 'email_context' => true] : [])];
        }
        $sources = [];
        if ($tool === 'list_processes') {
            $sources[] = ['proposal_id' => null, 'deterministic' => true,
                'content' => self::processCountLine((int) ($decoded['total_matching'] ?? 0), count($decoded['processes'] ?? []))];
        }
        foreach ($decoded[$collection] ?? [] as $row) {
            $id = match ($tool) {
                'list_processes' => (int) ($row['id'] ?? 0),
                'list_leads' => array_key_exists($row['id'] ?? 0, $result['process_links'] ?? [])
                    ? (int) $result['process_links'][$row['id']]
                    : (int) Lead::whereKey($row['id'] ?? 0)->value('proposal_id'),
                'list_notifications' => self::notificationProcess($row),
            };
            if (! $id && empty($result['tool_evidence'])) {
                continue;
            }
            $sources[] = ['proposal_id' => $id ?: null, 'deterministic' => $tool === 'list_processes',
                'tool_evidence' => isset($result['row_evidence'][(string) ($row['id'] ?? '')]) ? [$result['row_evidence'][(string) $row['id']]] : [],
                'display' => $tool === 'list_leads'
                    ? self::rowDisplay([$row['name'] ?? null, $row['status'] ?? null, $row['interest'] ?? null])
                    : ($tool === 'list_notifications' ? self::notificationDisplay($row) : ''),
                'content' => $tool === 'list_processes'
                    ? '- '.implode(' — ', array_filter(array_map(static fn ($value) => str_replace(["\r", "\n"], ' ', (string) $value),
                        [$row['number'] ?? $id, $row['stage'] ?? null, $row['priority_label'] ?? $row['priority'] ?? null, $row['assigned_to'] ?? null])))
                    : json_encode([$collection => [$row]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        }

        return $sources;
    }

    /**
     * The user's own message confirms the previous answer («sim, confirma»),
     * unambiguously (MidaConfirmation). Carries the preview's context.
     */
    public static function isConfirmation(#[SensitiveParameter] string $text): bool
    {
        return MidaConfirmation::isConfirmation($text);
    }

    /**
     * The preference to remember is in the user's own words of this turn: the
     * message asks to remember, and every content word of the value matches
     * a word the user wrote (first four letters, so «prefere» matches
     * «prefiro»). A value the model took from a document fails this.
     */
    public static function userStatedPreference(#[SensitiveParameter] string $userText, #[SensitiveParameter] array $args): bool
    {
        $words = static function (string $text): array {
            $ascii = strtolower((string) \Illuminate\Support\Str::ascii($text));

            return preg_split('/[^a-z0-9]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY);
        };
        $said = $words($userText);
        if (! preg_match('/\b(lembr|memoriz|guard|regist|nao te esquec|fica a saber|a partir de agora|de agora em diante)/', implode(' ', $said))) {
            return false;
        }
        // Every word counts, short ones included («o NIF ao zé»): words under
        // four letters must match exactly, longer ones by their first four.
        $exact = array_flip($said);
        $prefixes = array_flip(array_map(fn ($word) => substr($word, 0, 4), $said));
        $function = ['o', 'a', 'os', 'as', 'um', 'uma', 'e', 'de', 'do', 'da', 'dos', 'das', 'em', 'no', 'na', 'nos', 'nas',
            'que', 'se', 'por', 'com', 'me', 'te', 'lhe', 'ser', 'para', 'quando', 'utilizador', 'como'];
        // Negations and comparatives change the meaning: the value must carry
        // exactly the ones the user said (outside «não te esqueças»), no more,
        // no fewer. «prefiro respostas curtas» never becomes «menos curtas».
        // Polarity is exact (Francisco @330dc2cbb F3). Each negator, comparative
        // or intensifier is read with its scope: the content words after it
        // up to the end of its clause («não quero emails automáticos, …» →
        // não ⟶ emails, automáticos). The value must carry the same modifiers,
        // in the same order, over the same words. A moved, added, dropped or
        // swapped one («quer emails automáticos, não quer emails manuais»),
        // «nunca» → «sempre» or a double negative is refused. Verbs carry
        // polarity too («detesto» ≠ «gosta»), so they must be the user's own.
        $modifiers = ['nao', 'nunca', 'jamais', 'nem', 'sem', 'mais', 'menos', 'muito', 'pouco', 'demasiado', 'sempre', 'nada', 'nenhum', 'nenhuma', 'ninguem'];
        $verbs = ['quer', 'gost', 'pref', 'pede', 'deve', 'acho', 'esta', 'fica', 'tenh', 'quei'];
        $sequence = static function (string $text) use ($modifiers, $verbs, $function): array {
            $ascii = strtolower((string) \Illuminate\Support\Str::ascii($text));
            $out = [];
            foreach (preg_split('/[,.;:!?\n]+|\b(?:e|mas|ou|porque|pois)\b/', $ascii) as $clause) {
                $list = preg_split('/[^a-z0-9]+/', $clause, -1, PREG_SPLIT_NO_EMPTY);
                foreach ($list as $i => $word) {
                    if (! in_array($word, $modifiers, true)) {
                        continue;
                    }
                    $scope = [];
                    foreach (array_slice($list, $i + 1) as $next) {
                        if (strlen($next) >= 4 && ! in_array($next, $modifiers, true) && ! in_array($next, $function, true)
                            && ! in_array(substr($next, 0, 4), $verbs, true)) {
                            $scope[] = substr($next, 0, 4);
                        }
                    }
                    sort($scope);
                    $out[] = $word.'>'.implode(',', $scope);
                }
            }

            return $out;
        };
        $value = $words((string) ($args['value'] ?? ''));
        if ($sequence((string) ($args['value'] ?? '')) !== $sequence((string) preg_replace('/n[ãa]o\s+te\s+esque\w*/iu', ' ', $userText))) {
            return false;
        }
        foreach ($value as $word) {
            if (in_array($word, $function, true)) {
                continue;
            }
            if (strlen($word) < 4 ? ! isset($exact[$word]) : ! isset($prefixes[substr($word, 0, 4)])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The question points back at the context of an earlier turn rather than
     * at the latest answer only: «qual era o processo que estávamos a
     * analisar?», «voltando ao processo de há pouco», «continua com o
     * anterior». Matched on the user's own words, never on model output.
     */
    public static function refersToEarlierContext(#[SensitiveParameter] string $question): bool
    {
        return (bool) preg_match('/\b(?:est[áa]vamos|estivemos|tínhamos|tinhamos|fal[áa]mos|analis[áa]mos|vimos|discutimos|consult[áa]mos|abrimos'
            .'|de\s+h[áa]\s+(?:pouco|bocado)|h[áa]\s+bocado|de\s+antes|o\s+anterior|a\s+anterior|(?:o|a)\s+(?:mesmo|mesma)'
            .'|voltando\s+ao?|volta(?:r|mos)?\s+ao?|retom(?:a|ar|emos)|continua(?:r|mos)?|onde\s+(?:í|i)amos|onde\s+fic[áa]mos)\b/iu', $question);
    }

    public static function carried(MidaConversation $conversation, ?string $question = null): array
    {
        // Only an explicit follow-up imports earlier process context.
        // A fresh question lets tools resolve the requested source afresh.
        // Answering the previous preview («sim, confirma») is such a follow-up:
        // the write protocol needs that answer's process to repeat the call.
        $backReference = $question !== null && self::refersToEarlierContext($question);
        if ($question !== null && ! $backReference && ! self::isConfirmation($question)
            && ! preg_match('/\b(?:este|esse|esta|essa|estes|esses|estas|essas|neste|nesse|nesta|nessa|nestes|nesses|nestas|nessas|deste|desse|desta|dessa|anterior|anteriores|mesmo|mesma|responde|reescreve|traduz|resume|o\s+que\s+achas|e\s+agora|continua|explica\s+(?:apenas\s+)?(?:a|o|as|os)\s+(?:nota|notas|resposta|resultado))\b/iu', $question)) {
            return [];
        }
        // A reference to earlier context reaches the latest answer that had
        // process context, even past a general answer in between (or the
        // «não tenho esse histórico» that the question was reacting to).
        // Access and withdrawal are re-checked by the caller (snapshot).
        $last = $conversation->messages()->where('role', 'assistant')
            ->when($backReference, fn ($query) => $query->whereIn('id', DB::table('mida_message_proposals')->select('mida_message_id')))
            ->orderByDesc('id')->value('id');

        return DB::table('mida_message_proposals')
            ->where('mida_message_id', $last)
            ->distinct()->pluck('proposal_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * LF-100962: what the user reads for a notification row. The stored
     * notification keeps its text in data.title (data.message never existed);
     * the class name is internal and never shown.
     */
    private static function notificationDisplay(#[SensitiveParameter] array $row): string
    {
        $text = data_get($row, 'data.title') ?: data_get($row, 'data.message') ?: 'Notificação';
        $date = isset($row['created_at']) && strtotime((string) $row['created_at']) ? date('d/m/Y', strtotime((string) $row['created_at'])) : null;

        return self::rowDisplay([is_string($text) ? $text : 'Notificação', $date]);
    }

    private static function rowDisplay(array $values): string
    {
        return implode(' — ', array_filter(array_map(static fn ($value) => str_replace(["\r", "\n"], ' ', (string) $value), $values), static fn ($value) => $value !== ''));
    }

    public static function history(MidaConversation $conversation, int $processId, bool $emails = false): array
    {
        // New history is partitioned at its source. Mixed legacy text is never guessed into a partition.
        return DB::table('mida_message_fragments')
            ->join('mida_messages', 'mida_messages.id', '=', 'mida_message_fragments.message_id')
            ->where('mida_messages.conversation_id', $conversation->id)
            ->where('mida_message_fragments.proposal_id', $processId)
            ->when($emails, fn ($q) => $q->whereNotNull('email_dependencies'), fn ($q) => $q->whereNull('email_dependencies')->where('mida_message_fragments.state', 'active'))
            ->when($emails, fn ($q) => $q->orderByDesc('mida_messages.id')->limit(1), fn ($q) => $q->orderBy('mida_messages.id'))
            ->orderBy('position')
            ->get(['mida_messages.role', 'mida_message_fragments.content', 'mida_message_fragments.id', 'mida_message_fragments.state', 'mida_message_fragments.proposal_id', 'mida_message_fragments.email_dependencies'])
            ->filter(fn ($row) => ! $emails || ($row->state === 'active' && app(MidaFragmentStore::class)->emailVisible($row, \App\Models\User::findOrFail($conversation->user_id))))
            ->map(fn ($row) => ['role' => $row->role, 'content' => $row->content])->all();
    }

    private static function notificationProcess(#[SensitiveParameter] array $row): int
    {
        $data = $row['data'] ?? [];

        $ids = array_values(array_unique(array_filter([
            ($data['related_model_type'] ?? null) === Proposal::class ? (int) ($data['related_model_id'] ?? 0) : 0,
            (int) data_get($data, 'data.proposal_id', 0), (int) ($data['proposal_id'] ?? 0),
        ])));
        if (count($ids) > 1) {
            throw new \RuntimeException('Não foi possível separar os dados desta notificação.');
        }

        return $ids[0] ?? 0;
    }

    /** LF-101078: pt-PT count line for list_processes (singular/plural, no «1 processos»). */
    public static function processCountLine(int $total, int $shown): string
    {
        if ($total <= 0) {
            return 'Não foram encontrados processos.';
        }
        $line = $total === 1 ? 'Foi encontrado 1 processo' : 'Foram encontrados '.$total.' processos';
        if ($shown < $total) {
            $line .= $shown === 1 ? '; mostra-se 1' : '; mostram-se '.$shown;
        }

        return $line.'.';
    }
}
