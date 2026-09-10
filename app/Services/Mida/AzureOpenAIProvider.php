<?php

namespace App\Services\Mida;

use App\Services\Mida\Contracts\MidaProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Azure OpenAI chat-completions provider for Mida.
 *
 * Mirrors TheCalendar's AzureOpenAIProviderService: POSTs to the deployment's
 * chat/completions endpoint, supports tool calling, parses tool_calls + token
 * usage, and retries on HTTP 429 with backoff.
 */
class AzureOpenAIProvider implements MidaProvider
{
    private const MAX_ATTEMPTS = 3;

    /**
     * @param int|null $maxTokens Limite de tokens da RESPOSTA para esta instância.
     *   null = o da Mida (`services.mida.max_tokens`, MIDA_MAX_TOKENS, 2048).
     *   A extração da FINE (LF-1165) precisa de muito mais: uma FINE da CGD com
     *   vários cenários, devolvida com {value, confidence} por campo, não cabe
     *   em 2048 tokens — chegava cortada e o JSON não descodificava.
     */
    public function __construct(private readonly ?int $maxTokens = null)
    {
    }

    public function name(): string
    {
        return 'azure';
    }

    public function chat(array $messages, array $tools = []): array
    {
        $cfg = config('services.mida');
        $azure = $cfg['azure'];

        $endpoint = rtrim((string) $azure['endpoint'], '/');
        $deployment = $azure['deployment'];
        $apiVersion = $azure['api_version'];

        if (empty($endpoint) || empty($azure['api_key'])) {
            throw new RuntimeException('Mida (Azure OpenAI) não está configurado.');
        }

        $url = "{$endpoint}/openai/deployments/{$deployment}/chat/completions?api-version={$apiVersion}";

        $payload = [
            'messages' => $messages,
            'max_tokens' => $this->maxTokens ?? (int) $cfg['max_tokens'],
            'temperature' => (float) $cfg['temperature'],
        ];

        if (! empty($tools)) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        $attempt = 0;
        while (true) {
            $attempt++;

            $response = Http::withHeaders([
                'api-key' => $azure['api_key'],
                'Content-Type' => 'application/json',
            ])->timeout(60)->post($url, $payload);

            if ($response->status() === 429 && $attempt < self::MAX_ATTEMPTS) {
                $retryAfter = (int) ($response->header('Retry-After') ?: ($attempt * 5));
                usleep(max(1, $retryAfter) * 1_000_000);
                continue;
            }

            if (! $response->successful()) {
                Log::error('Mida Azure OpenAI error', [
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 1000),
                ]);

                if ($response->status() === 429) {
                    throw new RuntimeException('O serviço de IA está sobrecarregado. Tente novamente dentro de alguns minutos.');
                }

                throw new RuntimeException('Falha ao contactar o serviço de IA (HTTP ' . $response->status() . ').');
            }

            return $this->parse($response->json());
        }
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
