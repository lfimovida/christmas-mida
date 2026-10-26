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

        // Clear navigation commands must execute, not rely on the model
        // choosing a tool instead of merely saying "A abrir…".
        $command = app(MidaNavigation::class)->explicitCommand($userText);
        if ($command !== null) {
            $this->tools->forConversation($conversation->id);
            $result = $this->tools->execute('navigate_platform', $command, $user);
            $navigation = $result['ok'] ? ($result['navigation'] ?? null) : null;
            $content = $navigation
                ? 'A abrir ' . $navigation['label'] . '…'
                : (json_decode($result['content'], true)['error'] ?? 'Não foi possível abrir essa página.');
            $assistant = $conversation->messages()->create([
                'role' => 'assistant', 'content' => $content, 'tokens_used' => 0,
            ]);
            $assistant->navigation = $navigation;
            $this->maybeAutoTitle($conversation, $userText);
            if ($emit) {
                $emit('delta', ['text' => $content]);
            }

            return $assistant;
        }

        $history = $conversation->messages()
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->whereIn('role', ['user', 'assistant'])
            ->map(fn (MidaMessage $m) => ['role' => $m->role, 'content' => (string) $m->content])
            ->values()
            ->all();

        // LF-100363 — só as mensagens mais recentes que cabem no orçamento.
        $sent = self::withinBudget($history, (int) config('services.mida.history_max_tokens', 16000));
        $omitted = count($history) - count($sent);
        $history = $sent;

        // Long-term memory is part of the prompt, not part of the history: it has
        // to survive the end of a conversation, which the history never does.
        $system = MidaSystemPrompt::build(
            $user,
            $this->tools->availableWriteTools($user),
            $this->memoryBlock($user),
        );

        $messages = array_merge([['role' => 'system', 'content' => $system]], $history);
        if ($omitted > 0) {
            // Sem este aviso o modelo tomava o início da janela pelo início da
            // conversa e respondia «não falámos disso» a algo dito há 40 turnos.
            array_splice($messages, 1, 0, [[
                'role' => 'system',
                'content' => 'As mensagens mais antigas desta conversa foram omitidas por limite de tamanho. '
                    . 'Se o utilizador se referir a algo que não está acima, diga que já não o tem presente e peça que o repita.',
            ]]);
        }

        $toolDefs = $this->tools->definitionsForUser($user);
        $this->tools->forConversation($conversation->id);

        $maxIterations = (int) config('services.mida.max_tool_iterations', 6);
        $deadline = microtime(true) + (int) config('services.mida.timeout_seconds', 90);

        $totalTokens = 0;
        $final = null;
        $processIds = [];
        $navigation = null;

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
                foreach (MidaToolRegistry::proposalsTouched($tc['name'], is_array($args) ? $args : [], $result) as $processId) {
                    $processIds[$processId] = true;
                }
                if ($tc['name'] === 'navigate_platform' && $result['ok'] && isset($result['navigation'])) {
                    $navigation = $result['navigation'];
                    $final = ['content' => 'A abrir ' . $navigation['label'] . '…'];
                    if ($emit) {
                        $emit('delta', ['text' => $final['content']]);
                    }
                    // One navigation per turn; no extra model round-trip or subsequent action.
                    break 2;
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

        // ------------------------------------------- «descrever versus fazer» --
        // Terceiro caminho: o modelo NÃO chamou navigate_platform e mesmo assim
        // diz que está a navegar («Claro! A abrir o calendário… já o tem no
        // ecrã.» com navigation = NULL). Era o bug que esta feature existe para
        // corrigir e só o prompt o travava. Aqui a afirmação deixa de ficar por
        // verificar: ou cumprimos a navegação afirmada — e a frase passa a ser
        // verdade — ou a afirmação é substituída por uma frase honesta.
        //
        // TRÊS condições, e as três são precisas (revisão da PR #347):
        //   • o turno do UTILIZADOR tem de parecer um pedido de navegação. Sem
        //     isto, uma explicação como «Normalmente, quando vou abrir as
        //     comissões, filtro por mês» era executada — e a explicação (ou um
        //     total já calculado) era apagada;
        //   • o utilizador tem de ter nomeado O MESMO destino. O travão de cima
        //     pergunta SE quis navegar, nunca PARA ONDE: a resposta «A carregar
        //     os documentos do recibo para o servidor» a um «abre-me as
        //     comissões» levava-o a /documentos. Pediu X e a Mida afirma Y: não
        //     temos negócio nenhum a abrir Y;
        //   • a afirmação tem de ser a oração principal de uma frase sem
        //     condição nem negação (MidaNavigation::claims()).
        //
        // Quando a navegação é CUMPRIDA, o texto do modelo fica como está: a
        // frase dele passou a ser verdade, e reescrevê-la só podia destruir o
        // que a acompanhava. A confirmação gerada no servidor continua a ser a
        // dos outros dois caminhos, onde é o servidor que inventa a frase.
        //
        // As OUTRAS afirmações da mesma mensagem não podem ficar de pé: uma
        // navegação por turno, logo «A abrir o calendário. Vou abrir também os
        // processos.» deixava uma promessa por cumprir — o «descrever versus
        // fazer» a voltar pela porta que abrimos para o fechar. São substituídas,
        // mas SÓ quando já agimos neste turno (se não fizemos nada, não há
        // contradição nenhuma a desfazer) e SÓ quando o verbo não é ambíguo
        // (`certain`): «A carregar os documentos para o servidor» não é uma
        // promessa de navegação e não pode ser apagada por engano.
        //
        // Só afirmações que nomeiem um destino do catálogo podem ser fechadas
        // assim; uma afirmação vaga não tem nada de executável e continua a
        // depender da regra do prompt (MidaPromptInvariantsTest fixa-a).
        $navigator = app(MidaNavigation::class);
        if ($navigation === null && is_string($final['content'] ?? null) && $final['content'] !== ''
            && $navigator->navigationRequest($userText)) {
            $requested = $navigator->requestedDestinations($userText);
            $claims = $navigator->claims($final['content']);
            $edits = [];
            $fulfilled = null;
            foreach ($claims as $index => $claim) {
                if (!in_array($claim['destination'], $requested, true) || $navigation !== null) {
                    continue;   // pediu outra coisa, ou já navegámos: fica para baixo
                }
                $result = $this->tools->execute('navigate_platform', ['destination' => $claim['destination']], $user);
                if (($result['ok'] ?? false) && isset($result['navigation'])) {
                    $navigation = $result['navigation'];
                    $fulfilled = $index;
                } else {
                    $edits[$index] = json_decode($result['content'], true)['error']
                        ?? 'Não foi possível abrir essa página.';
                }
            }
            if ($navigation !== null || $edits !== []) {
                $honest = $navigation !== null
                    ? 'Só abro uma página de cada vez.'
                    : 'Não abri nenhuma página.';
                foreach ($claims as $index => $claim) {
                    if ($index === $fulfilled || isset($edits[$index]) || !$claim['certain']) {
                        continue;
                    }
                    $edits[$index] = $honest;
                }
            }
            if ($edits !== []) {
                $final['content'] = MidaNavigation::replaceSentences($final['content'], array_map(
                    fn ($index, $text) => [
                        'offset' => $claims[$index]['offset'],
                        'sentence' => $claims[$index]['sentence'],
                        'text' => $text,
                    ],
                    array_keys($edits),
                    $edits
                ));
            }
            // Em streaming os deltas já levaram o texto do modelo; é o
            // `done` que manda (o widget substitui o conteúdo por
            // data.content). Emitir outro delta duplicaria a frase.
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

        $assistant->navigation = $navigation;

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
     * LF-100363 — the most recent messages whose estimated size fits $budget,
     * in their original order. The newest message (the user's question of this
     * turn) always goes, even alone over budget: dropping it would answer
     * nothing. The window is contiguous — skipping one big old message to keep
     * an older small one would hand the model a conversation with a hole in it.
     *
     * Estimate, not a tokenizer: ~3 characters per token is pessimistic for
     * pt-PT with gpt-4o/gpt-4.1 (measured ≈ 3.5–4), plus a few tokens of
     * per-message framing. Over-counting only sends a little less history.
     *
     * @param  array<int, array{role: string, content: string}>  $history
     * @return array<int, array{role: string, content: string}>
     */
    public static function withinBudget(array $history, int $budget): array
    {
        $kept = [];
        $used = 0;
        for ($i = count($history) - 1; $i >= 0; $i--) {
            $cost = self::estimateTokens($history[$i]['content']);
            if ($kept !== [] && $used + $cost > $budget) {
                break;
            }
            $used += $cost;
            $kept[] = $history[$i];
        }

        return array_reverse($kept);
    }

    public static function estimateTokens(string $content): int
    {
        return 4 + (int) ceil(mb_strlen($content) / 3);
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
            $title = trim($userText);
            if (str_starts_with($title, '[Contexto:') && str_contains($title, '] ')) {
                $title = Str::after($title, '] ');
            }
            $conversation->update(['title' => Str::limit($title, 48)]);
        } else {
            $conversation->touch();
        }
    }
}
