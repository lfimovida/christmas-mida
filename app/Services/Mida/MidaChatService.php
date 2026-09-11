<?php

namespace App\Services\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Orchestrates a single Mida turn: assembles history + system prompt, runs the
 * bounded tool-calling loop against the provider, persists the assistant reply.
 *
 * Guardrails (ported from TheCalendar): max N tool iterations, a wall-clock
 * deadline, and graceful failure messages. No multi-tenant token budget — LF is
 * the only tenant — but per-message token usage is recorded for observability.
 */
class MidaChatService
{
    public function __construct(
        private readonly MidaProvider $provider,
        private readonly MidaToolRegistry $tools,
    ) {
    }

    public function send(MidaConversation $conversation, User $user, string $userText): MidaMessage
    {
        $question = $conversation->messages()->create([
            'role' => 'user',
            'content' => $userText,
        ]);

        $history = $conversation->messages()
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->whereIn('role', ['user', 'assistant'])
            ->map(fn (MidaMessage $m) => ['role' => $m->role, 'content' => (string) $m->content])
            ->values()
            ->all();

        $system = MidaSystemPrompt::build($user, $this->tools->availableWriteTools($user));
        $messages = array_merge([['role' => 'system', 'content' => $system]], $history);

        $toolDefs = $this->tools->definitionsForUser($user);

        $maxIterations = (int) config('services.mida.max_tool_iterations', 6);
        $deadline = microtime(true) + (int) config('services.mida.timeout_seconds', 90);

        $totalTokens = 0;
        $final = null;
        $processIds = [];

        for ($i = 0; $i < $maxIterations; $i++) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.');
            }

            $response = $this->provider->chat($messages, $toolDefs);
            $totalTokens += $response['total_tokens'];

            $isToolTurn = $response['finish_reason'] === 'tool_calls' && ! empty($response['tool_calls']);
            if (! $isToolTurn) {
                $final = $response;
                break;
            }

            // Append the assistant message that requested the tools.
            $messages[] = [
                'role' => 'assistant',
                'content' => $response['content'] ?? '',
                'tool_calls' => array_map(fn ($tc) => [
                    'id' => $tc['id'],
                    'type' => 'function',
                    'function' => ['name' => $tc['name'], 'arguments' => $tc['arguments']],
                ], $response['tool_calls']),
            ];

            // Execute each tool and append its result.
            foreach ($response['tool_calls'] as $tc) {
                $args = json_decode($tc['arguments'], true);
                $result = $this->tools->execute($tc['name'], is_array($args) ? $args : [], $user);
                $processId = $this->processTouched($tc['name'], is_array($args) ? $args : [], $result);
                if ($processId !== null) {
                    $processIds[$processId] = true;
                }
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $tc['id'],
                    'content' => $result['content'],
                ];
            }
        }

        // Ran out of iterations mid tool-loop: force a final answer without tools.
        if ($final === null) {
            $response = $this->provider->chat($messages, []);
            $totalTokens += $response['total_tokens'];
            $final = $response;
        }

        $assistant = $conversation->messages()->create([
            'role' => 'assistant',
            'content' => $final['content'] ?: 'Não consegui gerar uma resposta. Tente reformular a pergunta.',
            'tokens_used' => $totalTokens,
        ]);

        // Também os processos que esta CONVERSA já tocou antes. O histórico é
        // devolvido ao modelo a cada turno (ver $history acima), por isso um
        // "e o que achas?" sem ferramenta nenhuma continua a repetir as notas do
        // processo lido há dois turnos — e, sem isto, essa resposta não ficava
        // ligada a nada e escapava ao expurgo.
        $carried = DB::table('mida_message_proposals')
            ->join('mida_messages', 'mida_messages.id', '=', 'mida_message_proposals.mida_message_id')
            ->where('mida_messages.conversation_id', $conversation->id)
            ->pluck('mida_message_proposals.proposal_id')
            ->all();

        $this->linkToProcesses(
            [$question->id, $assistant->id],
            array_values(array_unique(array_merge(array_keys($processIds), $carried)))
        );

        $this->maybeAutoTitle($conversation, $userText);

        return $assistant;
    }

    /**
     * O id do processo que uma ferramenta leu ou escreveu com sucesso. Uma
     * chamada falhada (processo inexistente, fora do âmbito) não leu nada.
     */
    private function processTouched(string $tool, array $args, array $result): ?int
    {
        $argument = MidaToolRegistry::PROCESS_ARGUMENT[$tool] ?? null;
        if ($argument === null || ! ($result['ok'] ?? false)) {
            return null;
        }

        $id = (int) ($args[$argument] ?? 0);

        return $id > 0 ? $id : null;
    }

    /**
     * A pergunta e a resposta de um turno que tocou num processo ficam ligadas a
     * ele, para a retirada de consentimento as encontrar (LF-100199). A pergunta
     * também: é onde o utilizador escreve sobre o cliente.
     *
     * @param array<int, int> $messageIds
     * @param array<int, int> $processIds
     */
    private function linkToProcesses(array $messageIds, array $processIds): void
    {
        $rows = [];
        foreach ($processIds as $processId) {
            foreach ($messageIds as $messageId) {
                $rows[] = ['mida_message_id' => $messageId, 'proposal_id' => $processId];
            }
        }

        if ($rows !== []) {
            DB::table('mida_message_proposals')->insertOrIgnore($rows);
        }
    }

    private function maybeAutoTitle(MidaConversation $conversation, string $userText): void
    {
        $defaults = ['Nova conversa', 'New Conversation'];
        if (in_array($conversation->title, $defaults, true)) {
            $conversation->update(['title' => Str::limit(trim($userText), 48)]);
        } else {
            $conversation->touch();
        }
    }
}
