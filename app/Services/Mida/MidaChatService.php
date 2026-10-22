<?php

namespace App\Services\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\Contracts\MidaStreamingProvider;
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
    ) {}

    public function send(#[\SensitiveParameter] MidaConversation $conversation, #[\SensitiveParameter] User $user, #[\SensitiveParameter] string $userText): MidaMessage
    {
        return MidaPrivateQueries::run(fn () => $this->converse($conversation, $user, $userText, null));
    }

    /**
     * Streaming turn.
     *
     * @param  callable(string $event, array $data): void  $emit
     *                                                            Called with ('tool', ['name' => …, 'label' => …]) when a tool call
     *                                                            starts and ('delta', ['text' => …]) for each fragment of assistant
     *                                                            text. The caller is responsible for `done` / `error` — this method
     *                                                            returns the persisted message or throws.
     */
    public function stream(#[\SensitiveParameter] MidaConversation $conversation, #[\SensitiveParameter] User $user, #[\SensitiveParameter] string $userText, callable $emit): MidaMessage
    {
        return MidaPrivateQueries::run(fn () => $this->converse($conversation, $user, $userText, $emit));
    }

    // -------------------------------------------------------------- the turn --

    private function converse(#[\SensitiveParameter] MidaConversation $conversation, #[\SensitiveParameter] User $user, #[\SensitiveParameter] string $userText, ?callable $emit): MidaMessage
    {
        if (! MidaConversation::whereKey($conversation->id)->where('user_id', $user->id)->exists()) {
            throw new RuntimeException('A conversa já não está disponível.');
        }

        // Keep the authorising identity independent of a caller/provider that
        // mutates its User instance while a turn is in flight.
        if (\Illuminate\Support\Facades\DB::connection()->getDriverName() === 'mysql') {
            $user = $user->fresh(['roles']) ?? throw new RuntimeException('A conversa já não está disponível.');
        }

        $carried = MidaProvenance::carried($conversation, $userText);
        $store = app(MidaFragmentStore::class);
        $snapshots = $carried === [] ? [] : $store->snapshot($carried, $user);
        // Clear navigation commands must execute, not rely on the model
        // choosing a tool instead of merely saying "A abrir…".
        $command = app(MidaNavigation::class)->explicitCommand($userText);
        if ($command !== null) {
            $question = $carried === [] ? $conversation->messages()->create(['role' => 'user', 'content' => $userText, 'tool_calls' => ['memory_ids' => [], 'memory_versions' => []]])
                : $store->question($conversation, $userText, $user, $carried, $snapshots);
            $this->tools->forConversation($conversation->id);
            $result = $this->tools->execute('navigate_platform', $command, $user);
            $navigation = $result['ok'] ? ($result['navigation'] ?? null) : null;
            $content = $navigation
                ? 'A abrir '.$navigation['label'].'…'
                : (json_decode($result['content'], true)['error'] ?? 'Não foi possível abrir essa página.');
            $assistant = $conversation->messages()->create([
                'role' => 'assistant', 'content' => $content, 'tokens_used' => 0,
                'tool_calls' => ['memory_ids' => [], 'memory_versions' => []],
            ]);
            $assistant->navigation = $navigation;
            $this->maybeAutoTitle($conversation, $carried === [] ? $userText : 'Consulta de processos');
            if ($emit) {
                $store->emitValidated($conversation, $user, [], [], fn () => $emit('delta', ['text' => $content]));
            }

            return $assistant;
        }

        $memoryVersions = [];
        $toolEvidence = [];
        $messages = $this->promptMessages($conversation, $user, $userText, $memoryVersions, $carried, $toolEvidence);
        $sources = [];
        $memoryNotices = [];

        $toolDefs = $this->tools->definitionsForUser($user);
        $this->tools->forConversation($conversation->id);

        $maxIterations = (int) config('services.mida.max_tool_iterations', 6);
        $deadline = microtime(true) + (int) config('services.mida.timeout_seconds', 90);

        $totalTokens = 0;
        $final = null;
        $processIds = [];
        $navigation = null;
        $navigationWasEmitted = false;
        $bufferedDeltas = [];
        $liveDeltas = false;
        $validateContext = function () use (&$processIds, &$memoryVersions, &$snapshots, $carried, $store, $conversation, $user, &$toolEvidence): void {
            $versions = [];
            foreach (array_unique(array_merge($carried, array_keys($processIds))) as $id) {
                $versions[$id] = $snapshots[$id] ?? 0;
            }
            // Source-free turns still require a live, unchanged conversation owner.
            // Release all resource locks before calling the provider.
            $store->emitValidated($conversation, $user, $versions, $memoryVersions, function () use (&$toolEvidence, $user): void {
                if (! app(MidaToolEvidence::class)->valid($toolEvidence, $user->fresh(['roles']) ?? $user)) {
                    throw new RuntimeException('O contexto da Mida deixou de estar disponível.');
                }
            });
        };
        // Opaque history is excluded from prompts. Memory-only planning is buffered.
        $buffer = $emit === null ? null : function (string $event, array $data) use (&$bufferedDeltas, &$processIds, &$memoryVersions, &$snapshots, $carried, $emit, $conversation, $user, &$liveDeltas, $store, $deadline, &$toolEvidence): void {
            if ($event === 'delta') {
                $this->assertTurnActive($deadline);
                // Memory-tool planning text remains buffered until the mutation
                // has rebuilt the prompt; process-derived deltas use all sources.
                if ($toolEvidence === [] && ($memoryVersions === [] || $processIds !== [] || $carried !== [])) {
                    $versions = [];
                    foreach (array_unique(array_merge($carried, array_keys($processIds))) as $id) {
                        $versions[$id] = $snapshots[$id] ?? 0;
                    }
                    $store->emitValidated($conversation, $user, $versions, $memoryVersions, fn () => $emit($event, $data));
                    $liveDeltas = true;

                    return;
                }
                $bufferedDeltas[] = $data;
            }
        };

        for ($i = 0; $i < $maxIterations; $i++) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.');
            }

            // Private/history-derived deltas wait for lifecycle validation.
            $validateContext();
            $response = $this->ask($messages, $toolDefs, $buffer, $user, $conversation, $deadline, $validateContext);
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
                // The model may return a tool call after its input was revoked.
                // Validate before any new DB mutation or external search uses
                // arguments derived from that obsolete private prompt.
                $validateContext();
                if ($emit) {
                    $emit('tool', [
                        'name' => MidaToolRegistry::isKnownTool($tc['name']) ? $tc['name'] : 'unknown',
                        'label' => MidaToolRegistry::labelFor($tc['name']),
                    ]);
                }

                $args = json_decode($tc['arguments'], true);
                $memoryContextChanged = false;
                $runTool = function () use ($tc, $args, $user, $conversation, $userText, $carried, &$messages, &$memoryVersions, &$memoryContextChanged, &$toolEvidence) {
                    $result = $this->tools->executeForChat($tc['name'], is_array($args) ? $args : [], $user);
                    $result = MidaProvenance::constrainResult($tc['name'], $result);
                    if ($result['ok'] && in_array($tc['name'], ['remember', 'forget'], true)) {
                        // The old prompt is no longer a valid source after our own mutation.
                        $messages = $this->promptMessages($conversation, $user, $userText, $memoryVersions, $carried, $toolEvidence);
                        $memoryContextChanged = true;
                    }

                    return $result;
                };
                $requiredVersions = array_fill_keys(array_unique(array_merge($carried, array_keys($processIds))), 0);
                foreach ($requiredVersions as $id => $_) {
                    $requiredVersions[$id] = $snapshots[$id] ?? 0;
                }
                if ($tc['name'] === 'remember' && ($requiredVersions !== [] || $toolEvidence !== [])) {
                    // Preferences must not be learned from a prompt containing client/process data.
                    $notice = 'Não guardo memórias a partir de dados de processos. Para guardar uma preferência de trabalho, use uma conversa sem contexto de processos.';
                    $runTool = static fn () => ['ok' => false, 'content' => json_encode(['error' => $notice], JSON_UNESCAPED_UNICODE), 'privacy_notice' => $notice];
                }
                $result = ($memoryVersions !== [] || $requiredVersions !== []) && in_array($tc['name'], ['remember', 'forget'], true)
                    ? $store->memoryTool($memoryVersions, $user, $runTool, $requiredVersions) : $runTool();
                if (! empty($result['tool_evidence'])) {
                    $result['tool_evidence'] = app(MidaToolEvidence::class)->bindProcessContext(
                        (array) $result['tool_evidence'], array_unique(array_merge($carried, array_keys($processIds))),
                    );
                    $toolEvidence = array_merge($toolEvidence, (array) $result['tool_evidence']);
                }
                if (isset($result['privacy_notice'])) {
                    $memoryNotices[] = ['content' => $result['privacy_notice']];
                }
                if (! empty($result['memory_sources'])) {
                    foreach ($store->memorySnapshot($result['memory_sources'], $user) as $id => $version) {
                        $memoryVersions[$id] = isset($memoryVersions[$id]) && $memoryVersions[$id] !== $version ? 0 : $version;
                    }
                }
                foreach (MidaToolRegistry::proposalsTouched($tc['name'], is_array($args) ? $args : [], $result) as $processId) {
                    $processIds[$processId] = true;
                    if (array_key_exists($processId, $result['process_versions'] ?? [])) {
                        // A server-owned pre-read token must never be replaced
                        // by a fresh version obtained after its source changed.
                        $version = (int) $result['process_versions'][$processId];
                        $snapshots[$processId] = isset($snapshots[$processId]) && $snapshots[$processId] !== $version ? 0 : $version;
                    }
                }
                foreach (MidaProvenance::toolSources($tc['name'], is_array($args) ? $args : [], $result) as $source) {
                    if (! in_array($source, $sources, true)) {
                        $sources[] = $source;
                    }
                }
                // Capture lifecycle before the next provider call. A previously revoked process cannot
                // acquire a fresh token just because its old tool result arrived late.
                $uncaptured = array_diff(array_keys($processIds), array_keys($snapshots));
                if ($uncaptured !== []) {
                    $captured = $store->snapshot($uncaptured, $user);
                    foreach ($uncaptured as $id) {
                        $snapshots[$id] = $captured[$id] ?? 0;
                    }
                }
                if ($tc['name'] === 'navigate_platform' && $result['ok'] && isset($result['navigation'])) {
                    $navigation = $result['navigation'];
                    $final = ['content' => 'A abrir '.$navigation['label'].'…'];
                    if ($emit) {
                        if ($processIds === [] && $carried === [] && $memoryVersions === []) {
                            foreach ($bufferedDeltas as $delta) {
                                $emit('delta', $delta);
                            }
                            $bufferedDeltas = [];
                        }
                        $emit('delta', ['text' => $final['content']]);
                        $navigationWasEmitted = true;
                    }
                    // One navigation per turn; no extra model round-trip or subsequent action.
                    break 2;
                }
                if ($memoryContextChanged) {
                    $bufferedDeltas = [];
                    $messages[] = [
                        'role' => 'assistant', 'content' => '',
                        'tool_calls' => [['id' => $tc['id'], 'type' => 'function', 'function' => ['name' => $tc['name'], 'arguments' => $tc['arguments']]]],
                    ];
                }
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $tc['id'],
                    'content' => $result['content'],
                ];
                if ($memoryContextChanged) {
                    // Sibling calls were generated from the superseded prompt too.
                    continue 2;
                }
            }
            // Counts and list rows already have server-owned presentation.
            // They require no per-process model generation or discarded final.
            if ($sources !== [] && $carried === [] && collect($sources)->every(fn ($source) => $source['deterministic'] ?? false)) {
                $final = ['content' => ''];
                break;
            }
        }

        // Ran out of iterations mid tool-loop: force a final answer without tools.
        if ($final === null) {
            $validateContext();
            $response = $this->ask($messages, [], $buffer, $user, $conversation, $deadline, $validateContext);
            $totalTokens += $response['total_tokens'];
            $final = $response;
        }
        if ($toolEvidence !== []) {
            $validateContext();
        }
        $toolMetadata = ['source_role' => MidaProvenance::roleFingerprint($user), 'tool_evidence' => $toolEvidence,
            'tool_lead_ids' => app(MidaToolEvidence::class)->leadIds($toolEvidence)];
        $dependencies = array_values(array_unique(array_merge(array_keys($processIds), $carried)));
        // Unconverted leads and non-process notifications also need independent
        // server rows, so converting/erasing one source cannot erase the others.
        $hasRowSources = collect($sources)->contains(fn ($source) => ! empty($source['tool_evidence']));
        if (($dependencies !== [] || $hasRowSources) && $navigation === null) {
            $fragments = $this->responseFragments($final, $sources, $dependencies, $memoryVersions, $toolEvidence);
            $fragments = array_merge($fragments, $memoryNotices);
            $question = $store->question($conversation, $userText, $user, $dependencies, $snapshots, $memoryVersions, $toolEvidence);
            $assistant = $conversation->messages()->create([
                'role' => 'assistant', 'content' => null, 'content_format' => 'fragments', 'tokens_used' => $totalTokens, 'tool_calls' => $toolMetadata,
            ]);
            $store->write($assistant, $fragments, $user, $snapshots);
            if (in_array($conversation->title, ['Nova conversa', 'New Conversation'], true)) {
                $conversation->update(['title' => 'Consulta de processos']);
            } else {
                $conversation->touch();
            }
            $assistant = $assistant->fresh();
            if ($emit && ! $liveDeltas) {
                $store->emitMessage($assistant, $user, fn ($fresh) => $emit('delta', ['text' => (string) $fresh->content]));
            }

            return $assistant;
        }
        $final ??= ['content' => ''];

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
                if (! in_array($claim['destination'], $requested, true) || $navigation !== null) {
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
                    if ($index === $fulfilled || isset($edits[$index]) || ! $claim['certain']) {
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

        $content = $final['content'] ?: 'Não consegui gerar uma resposta. Tente reformular a pergunta.';
        if ($memoryVersions !== [] && $dependencies === []) {
            $assistant = $store->legacyTurn($conversation, $user, $userText, $content, $totalTokens, $memoryVersions, $toolEvidence);
        } else {
            $question = $dependencies === []
                ? $conversation->messages()->create(['role' => 'user', 'content' => $userText, 'tool_calls' => $toolMetadata + ['memory_ids' => [], 'memory_versions' => []]])
                : $store->question($conversation, $userText, $user, $dependencies, $snapshots, $memoryVersions, $toolEvidence);
            $assistant = $conversation->messages()->create([
                'role' => 'assistant', 'content' => $content, 'tokens_used' => $totalTokens,
                'tool_calls' => $toolMetadata + ['memory_ids' => [], 'memory_versions' => []],
            ]);
        }

        // Only server-owned navigation confirmations reach this path with process dependencies.

        $this->maybeAutoTitle($conversation, $dependencies === [] && $memoryVersions === [] ? $userText : 'Consulta de processos');

        $assistant->navigation = $navigation;

        if ($emit && ! $navigationWasEmitted && ! $liveDeltas) {
            if ($dependencies === [] && $memoryVersions === [] && $toolEvidence === [] && $bufferedDeltas !== []) {
                foreach ($bufferedDeltas as $delta) {
                    $emit('delta', $delta);
                }
            } else {
                $store->emitMessage($assistant, $user, fn ($fresh) => $emit('delta', ['text' => (string) $fresh->content]));
            }
        }

        return $assistant;
    }

    private function promptMessages(#[\SensitiveParameter] MidaConversation $conversation, #[\SensitiveParameter] User $user, #[\SensitiveParameter] string $userText, array &$memoryVersions, array $processContext = [], array &$toolEvidence = []): array
    {
        // A memory mutation rebuilds the prompt. Receipts from its superseded
        // context must not copy erased arguments into the new message metadata.
        $toolEvidence = [];
        $store = app(MidaFragmentStore::class);
        $historyRows = $conversation->messages()
            ->orderBy('created_at')->orderBy('id')
            ->get();
        $history = $store->readMessages($historyRows, function () use ($historyRows, $processContext, &$memoryVersions, &$toolEvidence): array {
            $links = \Illuminate\Support\Facades\DB::table('mida_message_proposals')->whereIn('mida_message_id', $historyRows->modelKeys())
                ->get()->groupBy('mida_message_id');
            // Preserve general history on new topics without importing unrelated
            // process data into their generation context.
            $historyRows = $historyRows->filter(function ($row) use ($links, $processContext) {
                if ((string) $row->content === 'Removido') {
                    return false;
                }
                $rowLinks = $links[$row->id] ?? collect();
                // Unknown legacy bytes cannot safely become dependencies of a new
                // process answer. Keep them in history, outside new model prompts.
                if ($rowLinks->isEmpty() && $row->getRawOriginal('content_format') === 'legacy'
                    && ! array_key_exists('memory_ids', $row->tool_calls ?? [])) {
                    return false;
                }

                return $rowLinks->every(fn ($link) => in_array((int) $link->proposal_id, $processContext, true));
            });
            $memoryVersions = [];
            $fragmentHistory = $historyRows->filter(fn ($row) => $row->getRawOriginal('content_format') === 'fragments')->modelKeys();
            $activePositions = $fragmentHistory === [] ? collect() : \Illuminate\Support\Facades\DB::table('mida_message_fragments')
                ->whereIn('message_id', $fragmentHistory)->where('state', 'active')->whereNotNull('content')->get(['message_id', 'position'])->groupBy('message_id');
            foreach ($historyRows as $row) {
                if ((string) $row->content !== 'Removido') {
                    $toolEvidence = array_merge($toolEvidence, $row->tool_calls['tool_evidence'] ?? []);
                }
                $versions = $row->tool_calls['memory_versions'] ?? [];
                foreach ($activePositions[$row->id] ?? [] as $part) {
                    foreach ($row->tool_calls['fragment_sources'][$part->position]['memory_versions'] ?? [] as $id => $version) {
                        $versions[$id] = isset($versions[$id]) && $versions[$id] !== $version ? 0 : $version;
                    }
                }
                foreach ($versions as $id => $version) {
                    $memoryVersions[$id] = isset($memoryVersions[$id]) && $memoryVersions[$id] !== $version ? 0 : $version;
                }
            }
            $history = $historyRows
                ->whereIn('role', ['user', 'assistant'])
                ->map(fn (MidaMessage $m) => ['role' => $m->role, 'content' => (string) $m->content])
                ->values()
                ->all();

            return $history;
        }, $user);
        $history[] = ['role' => 'user', 'content' => $userText];

        // Long-term memory is part of the prompt, not part of the history: it has
        // to survive the end of a conversation, which the history never does.
        $recalled = [];
        $memoryBlock = $this->memoryBlock($user, $recalled);
        if ($recalled !== []) {
            foreach ($store->memorySnapshot($recalled, $user) as $id => $version) {
                $memoryVersions[$id] = isset($memoryVersions[$id]) && $memoryVersions[$id] !== $version ? 0 : $version;
            }
        }
        if ($memoryVersions !== []) {
            $store->memoryTool($memoryVersions, $user, static fn () => null);
        }
        $system = MidaSystemPrompt::build(
            $user,
            $this->tools->availableWriteTools($user),
            $memoryBlock,
        );

        return array_merge([['role' => 'system', 'content' => $system]], $history);
    }

    /** Model synthesis is indivisible; server-owned source rows remain separable. */
    private function responseFragments(#[\SensitiveParameter] ?array $final, #[\SensitiveParameter] array $sources, array $dependencies, array $memoryVersions, array $toolEvidence = []): array
    {
        $fragments = [];
        $content = (string) ($final['content'] ?? '');
        if ($content !== '') {
            $fragments[] = ['proposal_ids' => $dependencies, 'memory_versions' => $memoryVersions, 'tool_evidence' => $toolEvidence, 'content' => $content];
        }
        foreach ($sources as $source) {
            $display = ($source['deterministic'] ?? false) ? $source['content'] : ($source['display'] ?? '');
            // Receipt-backed rows can be independent even without a process.
            // Preserve them separately from the indivisible model synthesis.
            if ($display !== '' && (($source['deterministic'] ?? false) || count($dependencies) > 1 || ! empty($source['tool_evidence']))) {
                $fragments[] = ['proposal_id' => $source['proposal_id'], 'tool_evidence' => $source['tool_evidence'] ?? [], 'content' => $display];
            }
        }

        return $fragments;
    }

    private function assertTurnActive(float $deadline): void
    {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.');
        }
        if (connection_aborted()) {
            throw new RuntimeException('A conversa já não está disponível.');
        }
    }

    /**
     * One provider round-trip, streamed or not, with the failure reported to
     * GlitchTip before it is re-thrown for the caller to turn into a PT-PT
     * message. Public errors expose only fixed operational messages.
     */
    private function ask(#[\SensitiveParameter] array $messages, #[\SensitiveParameter] array $tools, ?callable $emit, #[\SensitiveParameter] User $user, #[\SensitiveParameter] MidaConversation $conversation, float $deadline, callable $validateContext): array
    {
        try {
            $this->assertTurnActive($deadline);
            // Fail closed instead of silently dropping sources from provenance.
            if (strlen(json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > 96000) {
                throw new RuntimeException('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.');
            }
            $provider = $this->provider instanceof AzureOpenAIProvider
                ? $this->provider->withTurnBudget($deadline, function () use ($deadline, $validateContext): void {
                    $this->assertTurnActive($deadline);
                    $validateContext();
                }) : $this->provider;
            if ($emit === null) {
                $response = $provider->chat($messages, $tools);
                $this->assertTurnActive($deadline);

                return $response;
            }

            // A provider that cannot stream still answers, in one go: the user
            // loses the token-by-token effect, never the reply.
            if (! $provider instanceof MidaStreamingProvider) {
                $response = $provider->chat($messages, $tools);
                $this->assertTurnActive($deadline);
                if (($response['content'] ?? '') !== '') {
                    $emit('delta', ['text' => (string) $response['content']]);
                }

                return $response;
            }

            $response = $provider->chatStream($messages, $tools, function (string $text) use ($emit, $deadline) {
                $this->assertTurnActive($deadline);
                $emit('delta', ['text' => $text]);
            });
            $this->assertTurnActive($deadline);

            return $response;
        } catch (Throwable $e) {
            $this->reporter->captureProviderFailure(
                $e,
                $this->provider->name(),
                $e instanceof MidaProviderException ? $e->status : null,
                $user,
                $conversation->id,
                $emit !== null,
            );

            if ($e instanceof MidaProviderException) {
                throw new MidaProviderException(MidaProviderException::publicMessage($e->status), $e->status);
            }
            throw new MidaProviderException(MidaProviderException::publicFailure($e));
        }
    }

    /**
     * Recall must never be able to break a turn: a broken memory table degrades
     * Mida to a stateless assistant rather than taking the chat down with it.
     */
    private function memoryBlock(User $user, #[\SensitiveParameter] array &$snapshot): string
    {
        try {
            return $this->memory->promptBlock($user, $snapshot);
        } catch (Throwable $e) {
            $snapshot = [];
            $this->reporter->captureTurnFailure($e, $user, null, 'memory_recall');

            return '';
        }
    }

    private function maybeAutoTitle(#[\SensitiveParameter] MidaConversation $conversation, #[\SensitiveParameter] string $userText): void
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
