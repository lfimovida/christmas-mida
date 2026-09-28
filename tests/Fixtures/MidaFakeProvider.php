<?php

namespace Tests\Fixtures;

use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\Contracts\MidaStreamingProvider;
use RuntimeException;

/**
 * A scripted stand-in for Azure OpenAI.
 *
 * Bound over MidaProvider in the container, it turns MidaChatService from an
 * unassertable black box into something with a visible seam:
 *
 *   - it RECORDS every request the service builds — the message array (system
 *     prompt, history, assistant tool_calls turns, tool result turns) and the
 *     tool catalogue offered. Those are ours, not the model's, so they can be
 *     asserted exactly and for free.
 *   - it REPLAYS a queued script — a tool call, then an answer — so the tool
 *     loop, the dry-run protocol and the error path all run end to end with no
 *     network, no API cost and no flakiness.
 *
 * Everything this double lets us pin is behaviour we wrote. Whether the real
 * model *picks* the right tool for a sentence is a different question, and only
 * the live suite can answer it (tests/Feature/Mida/MidaLiveEvalTest.php).
 *
 * ------------------------------------------------------------------ streaming
 * O duplo implementa TAMBÉM MidaStreamingProvider. Sem isso, o
 * MidaChatService caía sempre no ramo `! $provider instanceof
 * MidaStreamingProvider` e o chatStream() real nunca corria em teste nenhum —
 * o caminho streaming do servidor era, na prática, território por cobrir.
 * chatStream() aqui reproduz a forma do Azure: um turno de ferramenta pode
 * trazer um PREÂMBULO de texto antes da tool_call (é o que o modelo faz
 * mesmo), e esse preâmbulo sai pelo $onDelta. É assim que se torna assertável
 * a divergência entre o que o browser vê a chegar e o que fica persistido.
 */
class MidaFakeProvider implements MidaProvider, MidaStreamingProvider
{
    /** @var array<int, array{messages: array, tools: array}> */
    public array $requests = [];

    /** Quantos turnos passaram por chatStream() em vez de chat(). */
    public int $streamedTurns = 0;

    /** @var array<int, array> queued responses, FIFO */
    private array $script = [];

    /** Response handed back once the script runs dry. */
    private ?array $fallback = null;

    public function name(): string
    {
        return 'fake';
    }

    /** Queue a turn in which the model asks for one tool. */
    public function willCallTool(string $tool, array $arguments = [], string $id = 'call_1'): self
    {
        $this->script[] = self::toolCallResponse($tool, $arguments, $id);

        return $this;
    }

    /**
     * O mesmo, mas com o modelo a dizer algo ANTES de pedir a ferramenta.
     *
     * É a forma real de um turno do Azure: os deltas de `content` chegam antes
     * dos fragmentos de `tool_calls`, pelo que o preâmbulo já está no ecrã (e já
     * foi lido em voz alta) quando o servidor decide o que persistir.
     */
    public function willCallToolAfterSaying(string $preamble, string $tool, array $arguments = [], string $id = 'call_1'): self
    {
        $response = self::toolCallResponse($tool, $arguments, $id);
        $response['content'] = $preamble;
        $this->script[] = $response;

        return $this;
    }

    /** Queue a plain text answer (finish_reason=stop). */
    public function willAnswer(string $content): self
    {
        $this->script[] = self::answerResponse($content);

        return $this;
    }

    /**
     * Answer every turn with the same tool call — used to prove the iteration
     * bound in MidaChatService actually stops the loop.
     */
    public function alwaysCallsTool(string $tool, array $arguments = []): self
    {
        $this->fallback = self::toolCallResponse($tool, $arguments, 'call_loop');

        return $this;
    }

    /** Answer every unscripted turn with this text. */
    public function alwaysAnswers(string $content): self
    {
        $this->fallback = self::answerResponse($content);

        return $this;
    }

    public function chat(array $messages, array $tools = []): array
    {
        $this->requests[] = ['messages' => $messages, 'tools' => $tools];

        if ($this->script !== []) {
            return array_shift($this->script);
        }

        if ($this->fallback !== null) {
            // The forced final turn is called with NO tools; honour that by
            // degrading a fallback tool-call into an answer, exactly as a real
            // model would when handed an empty catalogue.
            if ($tools === [] && $this->fallback['finish_reason'] === 'tool_calls') {
                return self::answerResponse('Não consegui concluir com as ferramentas disponíveis.');
            }

            return $this->fallback;
        }

        throw new RuntimeException(
            'MidaFakeProvider: turn ' . count($this->requests) . ' was not scripted. '
            . 'Queue another willAnswer()/willCallTool(), or set alwaysAnswers().'
        );
    }

    /**
     * O mesmo turno que chat(), com os fragmentos de texto entregues ao $onDelta.
     *
     * Deliberadamente grosseiro — um delta por turno, não um por token: o que os
     * testes precisam de pinar é QUANDO o texto sai, não em quantos pedaços. Um
     * turno de ferramenta só emite alguma coisa se tiver preâmbulo, tal como o
     * provider real.
     */
    public function chatStream(array $messages, array $tools, callable $onDelta): array
    {
        $this->streamedTurns++;
        $response = $this->chat($messages, $tools);

        $text = (string) ($response['content'] ?? '');
        if ($text !== '') {
            $onDelta($text);
        }

        return $response;
    }

    // ------------------------------------------------------------ inspection

    public function turns(): int
    {
        return count($this->requests);
    }

    /** The request of a given turn (0-based). */
    public function request(int $turn = 0): array
    {
        if (! isset($this->requests[$turn])) {
            throw new RuntimeException("MidaFakeProvider: no request recorded for turn {$turn}.");
        }

        return $this->requests[$turn];
    }

    /** The system prompt sent on a given turn. */
    public function systemPrompt(int $turn = 0): string
    {
        foreach ($this->request($turn)['messages'] as $message) {
            if (($message['role'] ?? null) === 'system') {
                return (string) $message['content'];
            }
        }

        return '';
    }

    /** Names of the tools offered on a given turn. */
    public function offeredTools(int $turn = 0): array
    {
        return array_map(
            fn (array $definition) => $definition['function']['name'],
            $this->request($turn)['tools']
        );
    }

    /** Messages of a given role sent on a turn. */
    public function messagesWithRole(string $role, int $turn = 0): array
    {
        return array_values(array_filter(
            $this->request($turn)['messages'],
            fn (array $m) => ($m['role'] ?? null) === $role
        ));
    }

    /** Decoded content of the tool-result messages seen on a turn. */
    public function toolResults(int $turn = 0): array
    {
        return array_map(
            fn (array $m) => json_decode((string) $m['content'], true),
            $this->messagesWithRole('tool', $turn)
        );
    }

    // -------------------------------------------------------------- builders

    private static function toolCallResponse(string $tool, array $arguments, string $id): array
    {
        return [
            'content' => null,
            'tool_calls' => [[
                'id' => $id,
                'name' => $tool,
                // The real provider hands back arguments as a JSON *string*, and
                // MidaChatService json_decodes it. Keeping that shape is the point:
                // a double that passed an array would hide a decoding bug.
                'arguments' => json_encode($arguments, JSON_UNESCAPED_UNICODE),
            ]],
            'finish_reason' => 'tool_calls',
            'prompt_tokens' => 100,
            'completion_tokens' => 20,
            'total_tokens' => 120,
        ];
    }

    private static function answerResponse(string $content): array
    {
        return [
            'content' => $content,
            'tool_calls' => [],
            'finish_reason' => 'stop',
            'prompt_tokens' => 100,
            'completion_tokens' => 30,
            'total_tokens' => 130,
        ];
    }
}
