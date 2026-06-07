<?php

namespace App\Services\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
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
        $conversation->messages()->create([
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

        $this->maybeAutoTitle($conversation, $userText);

        return $assistant;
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
