<?php

namespace App\Services\Mida;

use App\Services\Mida\Contracts\MidaStreamingProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Azure OpenAI chat-completions provider for Mida.
 *
 * Mirrors TheCalendar's AzureOpenAIProviderService: POSTs to the deployment's
 * chat/completions endpoint, supports tool calling, parses tool_calls + token
 * usage, and retries on HTTP 429 with backoff.
 *
 * chatStream() is the same call with "stream": true. Azure then answers with an
 * SSE body whose chunks each carry a delta; the assembled result has exactly the
 * shape chat() returns, so the caller's tool loop does not care which one ran.
 */
class AzureOpenAIProvider implements MidaStreamingProvider
{
    private const MAX_ATTEMPTS = 3;

    public function name(): string
    {
        return 'azure';
    }

    public function chat(array $messages, array $tools = []): array
    {
        $payload = $this->payload($messages, $tools);

        $attempt = 0;
        while (true) {
            $attempt++;

            $response = Http::withHeaders($this->headers())
                ->timeout(60)
                ->post($this->url(), $payload);

            if ($response->status() === 429 && $attempt < self::MAX_ATTEMPTS) {
                $retryAfter = (int) ($response->header('Retry-After') ?: ($attempt * 5));
                usleep(max(1, $retryAfter) * 1_000_000);
                continue;
            }

            if (! $response->successful()) {
                throw $this->httpFailure($response->status(), $response->body(), false);
            }

            return $this->parse($response->json());
        }
    }

    /**
     * Streaming variant. $onDelta is invoked with each fragment of assistant
     * text as Azure produces it; the return value is the fully assembled turn
     * (content, tool_calls, finish_reason, usage) so the tool loop is unchanged.
     *
     * Two things make this more than "chat() with a flag":
     *
     * 1. tool_calls arrive FRAGMENTED. The first chunk for a call carries the id
     *    and the function name; the arguments then dribble in across many chunks
     *    as raw JSON text. They are keyed by `index`, so we accumulate per index
     *    and only hand the call back once the stream is finished — executing a
     *    tool on half-parsed arguments is how you delete the wrong record.
     * 2. usage is NOT in the chunks by default. stream_options.include_usage
     *    asks Azure for a final, choice-less chunk carrying it; older api-versions
     *    ignore the option, in which case the tokens land as 0 rather than
     *    breaking the turn (accounting degrades, the reply does not).
     */
    public function chatStream(array $messages, array $tools, callable $onDelta): array
    {
        $payload = $this->payload($messages, $tools);
        $payload['stream'] = true;
        $payload['stream_options'] = ['include_usage' => true];

        $attempt = 0;
        while (true) {
            $attempt++;

            $response = Http::withHeaders($this->headers())
                ->withOptions(['stream' => true])
                ->timeout(120)
                ->post($this->url(), $payload);

            if ($response->status() === 429 && $attempt < self::MAX_ATTEMPTS) {
                $retryAfter = (int) ($response->header('Retry-After') ?: ($attempt * 5));
                usleep(max(1, $retryAfter) * 1_000_000);
                continue;
            }

            if (! $response->successful()) {
                // An error body on a streaming request is a normal JSON body; the
                // stream never started, so reading it whole is safe.
                throw $this->httpFailure($response->status(), (string) $response->body(), true);
            }

            return $this->consume($response->toPsrResponse()->getBody(), $onDelta);
        }
    }

    // ------------------------------------------------------------ internals --

    private function config(): array
    {
        $cfg = config('services.mida');
        $azure = $cfg['azure'];

        if (empty($azure['endpoint']) || empty($azure['api_key'])) {
            throw new RuntimeException('Mida (Azure OpenAI) não está configurado.');
        }

        return [$cfg, $azure];
    }

    private function url(): string
    {
        [, $azure] = $this->config();

        $endpoint = rtrim((string) $azure['endpoint'], '/');

        return "{$endpoint}/openai/deployments/{$azure['deployment']}/chat/completions?api-version={$azure['api_version']}";
    }

    private function headers(): array
    {
        [, $azure] = $this->config();

        return [
            'api-key' => $azure['api_key'],
            'Content-Type' => 'application/json',
        ];
    }

    private function payload(array $messages, array $tools): array
    {
        [$cfg] = $this->config();

        $payload = [
            'messages' => $messages,
            'max_tokens' => (int) $cfg['max_tokens'],
            'temperature' => (float) $cfg['temperature'],
        ];

        if (! empty($tools)) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        return $payload;
    }

    /**
     * A user-facing RuntimeException carrying the Azure status, so the caller can
     * report the status to GlitchTip without re-parsing the message.
     */
    private function httpFailure(int $status, string $body, bool $streaming): RuntimeException
    {
        Log::error('Mida Azure OpenAI error', [
            'status' => $status,
            'streaming' => $streaming,
            'body' => mb_substr($body, 0, 1000),
        ]);

        $message = $status === 429
            ? 'O serviço de IA está sobrecarregado. Tente novamente dentro de alguns minutos.'
            : 'Falha ao contactar o serviço de IA (HTTP ' . $status . ').';

        return new MidaProviderException($message, $status);
    }

    /**
     * Read the SSE body incrementally and assemble the turn.
     *
     * @param  \Psr\Http\Message\StreamInterface  $body
     */
    private function consume($body, callable $onDelta): array
    {
        $buffer = '';
        $content = '';
        $finishReason = 'stop';
        $usage = [];
        /** @var array<int, array{id: string, name: string, arguments: string}> $toolCalls */
        $toolCalls = [];

        while (! $body->eof()) {
            $chunk = $body->read(8192);
            if ($chunk === '') {
                continue;
            }

            $buffer .= $chunk;

            // SSE frames are separated by a blank line, but Azure sends one
            // `data:` line per frame, so splitting on newlines is enough and
            // avoids holding a frame back waiting for its terminator.
            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $newline));
                $buffer = substr($buffer, $newline + 1);

                if ($line === '' || ! str_starts_with($line, 'data:')) {
                    continue;
                }

                $data = trim(substr($line, 5));
                if ($data === '' || $data === '[DONE]') {
                    continue;
                }

                $json = json_decode($data, true);
                if (! is_array($json)) {
                    continue;
                }

                if (isset($json['usage']) && is_array($json['usage'])) {
                    $usage = $json['usage'];
                }

                // Azure's content filter emits a first chunk with an empty
                // choices array; it is not an error, just nothing to add.
                $choice = $json['choices'][0] ?? null;
                if (! is_array($choice)) {
                    continue;
                }

                if (! empty($choice['finish_reason'])) {
                    $finishReason = $choice['finish_reason'];
                }

                $delta = $choice['delta'] ?? [];

                $text = $delta['content'] ?? null;
                if (is_string($text) && $text !== '') {
                    $content .= $text;
                    $onDelta($text);
                }

                foreach ($delta['tool_calls'] ?? [] as $fragment) {
                    $index = (int) ($fragment['index'] ?? 0);

                    if (! isset($toolCalls[$index])) {
                        $toolCalls[$index] = ['id' => '', 'name' => '', 'arguments' => ''];
                    }

                    if (! empty($fragment['id'])) {
                        $toolCalls[$index]['id'] = $fragment['id'];
                    }
                    if (! empty($fragment['function']['name'])) {
                        $toolCalls[$index]['name'] .= $fragment['function']['name'];
                    }
                    if (isset($fragment['function']['arguments'])) {
                        $toolCalls[$index]['arguments'] .= $fragment['function']['arguments'];
                    }
                }
            }
        }

        ksort($toolCalls);

        // A call whose arguments never arrived is not executable; default it to
        // an empty object rather than letting json_decode fail downstream.
        $assembled = [];
        foreach ($toolCalls as $call) {
            if ($call['name'] === '') {
                continue;
            }
            $assembled[] = [
                'id' => $call['id'],
                'name' => $call['name'],
                'arguments' => $call['arguments'] !== '' ? $call['arguments'] : '{}',
            ];
        }

        // Some deployments report finish_reason "stop" on the last text chunk and
        // only then stream the tool call. Trust the tool calls over the reason.
        if ($assembled !== [] && $finishReason !== 'tool_calls') {
            $finishReason = 'tool_calls';
        }

        return [
            'content' => $content !== '' ? $content : null,
            'tool_calls' => $assembled,
            'finish_reason' => $finishReason,
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
        ];
    }

    private function parse(array $body): array
    {
        $choice = $body['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $usage = $body['usage'] ?? [];

        $toolCalls = [];
        foreach ($message['tool_calls'] ?? [] as $tc) {
            $toolCalls[] = [
                'id' => $tc['id'] ?? '',
                'name' => $tc['function']['name'] ?? '',
                'arguments' => $tc['function']['arguments'] ?? '{}',
            ];
        }

        return [
            'content' => $message['content'] ?? null,
            'tool_calls' => $toolCalls,
            'finish_reason' => $choice['finish_reason'] ?? 'stop',
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
        ];
    }
}
