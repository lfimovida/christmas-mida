<?php

namespace App\Services\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\Contracts\MidaStreamingProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Orchestrates a single Mida turn: assembles history + system prompt, runs the
 * bounded tool-calling loop against the provider, persists the assistant reply.
 *
 * Guardrails (ported from TheCalendar): max N tool iterations, a wall-clock
 * deadline, and graceful failure messages. No multi-tenant token budget — LF is
 * the only tenant — but per-message token usage is recorded for observability.
 *
 * send() and stream() are the SAME turn. Both go through converse(); the only
 * difference is that stream() passes an emitter, which makes the loop use the
 * provider's streaming call and publish `tool` / `delta` events as it goes. The
 * persisted assistant message is therefore identical either way — that is the
 * point of sharing the method rather than writing a second loop that drifts.
 */
class MidaChatService
{
    public function __construct(
        private readonly MidaProvider $provider,
        private readonly MidaToolRegistry $tools,
        private readonly MidaMemoryService $memory,
        private readonly MidaErrorReporter $reporter,
    ) {
    }

    public function send(MidaConversation $conversation, User $user, string $userText): MidaMessage
    {
        return $this->converse($conversation, $user, $userText, null);
    }

    /**
     * Streaming turn.
     *
     * @param callable(string $event, array $data): void $emit
     *        Called with ('tool', ['name' => …, 'label' => …]) when a tool call
     *        starts and ('delta', ['text' => …]) for each fragment of assistant
     *        text. The caller is responsible for `done` / `error` — this method
     *        returns the persisted message or throws.
     */
    public function stream(MidaConversation $conversation, User $user, string $userText, callable $emit): MidaMessage
    {
        return $this->converse($conversation, $user, $userText, $emit);
    }

    // -------------------------------------------------------------- the turn --

    private function converse(MidaConversation $conversation, User $user, string $userText, ?callable $emit): MidaMessage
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

        // Long-term memory is part of the prompt, not part of the history: it has
        // to survive the end of a conversation, which the history never does.
        $system = MidaSystemPrompt::build(
            $user,
            $this->tools->availableWriteTools($user),
            $this->memoryBlock($user),
        );

        $messages = array_merge([['role' => 'system', 'content' => $system]], $history);

        $toolDefs = $this->tools->definitionsForUser($user);
        $this->tools->forConversation($conversation->id);

        $maxIterations = (int) config('services.mida.max_tool_iterations', 6);
        $deadline = microtime(true) + (int) config('services.mida.timeout_seconds', 90);

        $totalTokens = 0;
        $final = null;
        $processIds = [];

        for ($i = 0; $i < $maxIterations; $i++) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.');
            }

            $response = $this->ask($messages, $toolDefs, $emit, $user, $conversation);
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

            // Execute each tool and append its result. Tool execution is never
            // streamed — it is a database round-trip, not a token generator — but
            // the UI is told it started so it can show progress (and Mida can
            // fill the silence) instead of freezing for a second or two.
            foreach ($response['tool_calls'] as $tc) {
                if ($emit) {
                    $emit('tool', [
                        'name' => $tc['name'],
                        'label' => MidaToolRegistry::labelFor($tc['name']),
                    ]);
                }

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
            $response = $this->ask($messages, [], $emit, $user, $conversation);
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
     * One provider round-trip, streamed or not, with the failure reported to
     * GlitchTip before it is re-thrown for the caller to turn into a PT-PT
     * message. The exception itself is untouched: the user-facing text and the
     * 503 behaviour stay exactly as they were.
     */
    private function ask(array $messages, array $tools, ?callable $emit, User $user, MidaConversation $conversation): array
    {
        try {
            if ($emit === null) {
                return $this->provider->chat($messages, $tools);
            }

            // A provider that cannot stream still answers, in one go: the user
            // loses the token-by-token effect, never the reply.
            if (! $this->provider instanceof MidaStreamingProvider) {
                $response = $this->provider->chat($messages, $tools);
                if (($response['content'] ?? '') !== '') {
                    $emit('delta', ['text' => (string) $response['content']]);
                }

                return $response;
            }

            return $this->provider->chatStream($messages, $tools, function (string $text) use ($emit) {
                $emit('delta', ['text' => $text]);
            });
        } catch (Throwable $e) {
            $this->reporter->captureProviderFailure(
                $e,
                $this->provider->name(),
                $e instanceof MidaProviderException ? $e->status : null,
                $user,
                $conversation->id,
                $emit !== null,
            );

            throw $e;
        }
    }

    /**
     * Recall must never be able to break a turn: a broken memory table degrades
     * Mida to a stateless assistant rather than taking the chat down with it.
     */
    private function memoryBlock(User $user): string
    {
        try {
            return $this->memory->promptBlock($user);
        } catch (Throwable $e) {
            $this->reporter->captureTurnFailure($e, $user, null, 'memory_recall');

            return '';
        }
    }

    /**
     * O id do processo que uma ferramenta leu, escreveu ou criou com sucesso.
     * Uma chamada falhada (processo inexistente, fora do âmbito) não leu nada.
     */
    private function processTouched(string $tool, array $args, array $result): ?int
    {
        if (! ($result['ok'] ?? false)) {
            return null;
        }

        if (in_array($tool, MidaToolRegistry::PROCESS_RESULT, true)) {
            $decoded = json_decode((string) ($result['content'] ?? ''), true);
            $id = is_array($decoded) ? (int) ($decoded['process_id'] ?? 0) : 0;

            return $id > 0 ? $id : null;
        }

        $argument = MidaToolRegistry::PROCESS_ARGUMENT[$tool] ?? null;
        if ($argument === null) {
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
