<?php

namespace App\Services\Mida;

use App\Models\Lead;
use App\Models\MidaConversation;
use App\Models\Proposal;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** Partition source records before generation; model output never chooses its own provenance. */
final class MidaProvenance
{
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
            if ($ids === [] && ! in_array($tool, ['get_current_user', 'navigate_platform', 'search_product_docs', 'search_user_manual', 'search_dre', 'search_asf', 'search_bdp', 'search_impic', 'get_process_pipeline_counts', 'get_leads_pipeline_counts'], true)) {
                return [];
            }

            return [['proposal_id' => $ids[0] ?? null, 'content' => $result['content']]];
        }
        $sources = [];
        if ($tool === 'list_processes') {
            $sources[] = ['proposal_id' => null, 'deterministic' => true,
                'content' => 'Foram encontrados '.(int) ($decoded['total_matching'] ?? 0).' processos; apresentados '.count($decoded['processes'] ?? []).'.'];
        }
        foreach ($decoded[$collection] ?? [] as $row) {
            $id = match ($tool) {
                'list_processes' => (int) ($row['id'] ?? 0),
                'list_leads' => array_key_exists($row['id'] ?? 0, $result['process_links'] ?? [])
                    ? (int) $result['process_links'][$row['id']]
                    : (int) Lead::whereKey($row['id'] ?? 0)->value('proposal_id'),
                'list_notifications' => self::notificationProcess($row),
            };
            if (! $id) {
                continue;
            }
            $sources[] = ['proposal_id' => $id ?: null, 'deterministic' => $tool === 'list_processes',
                'content' => $tool === 'list_processes'
                    ? '- '.implode(' — ', array_filter(array_map(static fn ($value) => str_replace(["\r", "\n"], ' ', (string) $value),
                        [$row['number'] ?? $id, $row['stage'] ?? null, $row['priority'] ?? null, $row['assigned_to'] ?? null])))
                    : json_encode([$collection => [$row]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        }

        return $sources;
    }

    public static function carried(MidaConversation $conversation, ?string $question = null): array
    {
        // A new topic does not inherit every process ever visited in this chat.
        if ($question !== null && preg_match('/^(?:olá[.!\s]*|obrigad[oa][.!\s]*|como\b.*\b(?:crio|criar|posso|funciona|abro|abrir)\b.*\b(?:lead|processo|calendário|comissões|Mida)\b.*)$/iu', $question)
            && ! preg_match('/\b(?:este|esse|esta|essa|anterior|mesmo)\b/iu', $question)) {
            return [];
        }
        $last = $conversation->messages()->where('role', 'assistant')->orderByDesc('id')->value('id');

        return DB::table('mida_message_proposals')
            ->where('mida_message_id', $last)
            ->distinct()->pluck('proposal_id')->map(fn ($id) => (int) $id)->all();
    }

    public static function history(MidaConversation $conversation, int $processId): array
    {
        // New history is partitioned at its source. Mixed legacy text is never guessed into a partition.
        return DB::table('mida_message_fragments')
            ->join('mida_messages', 'mida_messages.id', '=', 'mida_message_fragments.message_id')
            ->where('mida_messages.conversation_id', $conversation->id)
            ->where('mida_message_fragments.proposal_id', $processId)
            ->where('mida_message_fragments.state', 'active')
            ->orderBy('mida_messages.id')->orderBy('position')
            ->get(['mida_messages.role', 'mida_message_fragments.content'])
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
}
