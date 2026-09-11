<?php

namespace App\Services\Mida;

use App\Services\Mida\Contracts\MidaProvider;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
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

    /** LF-100211 (S3) — quota por minuto esgotada mesmo depois de esperar. */
    public const RATE_LIMITED_MESSAGE = 'O serviço de IA está no limite de utilização neste momento — tenta novamente dentro de um minuto.';

    /** LF-100211 (S3) — ligação falhada ou tempo limite; nunca o texto do cURL (traz o endpoint). */
    public const UNREACHABLE_MESSAGE = 'Não foi possível contactar o serviço de IA (a ligação falhou ou demorou demasiado) — tenta novamente dentro de instantes.';

    /** @var Closure(float): void */
    private readonly Closure $sleeper;

    /**
     * Revisão L-3 — deployments (endpoint|deployment|api-version) que já
     * recusaram o `response_format` NESTA instância: as chamadas seguintes do
     * mesmo pedido não pagam outro 400. Por instância, não estático: a FINE e o
     * relatório recebem um provider novo em cada resolução (AppServiceProvider),
     * e um 400 causado pelo prompt desligava o JSON mode para todas as FINEs
     * seguintes desse worker PHP.
     *
     * @var array<string, true>
     */
    private array $responseFormatRejected = [];

    /**
     * @param int|null $maxTokens Limite de tokens da RESPOSTA para esta instância.
     *   null = o da Mida (`services.mida.max_tokens`, MIDA_MAX_TOKENS, 2048).
     *   A extração da FINE (LF-1165) precisa de muito mais: uma FINE da CGD com
     *   vários cenários, devolvida com {value, confidence} por campo, não cabe
     *   em 2048 tokens — chegava cortada e o JSON não descodificava.
     * @param int|null $rateLimitBudgetSeconds LF-100211 (R1) — espera TOTAL
     *   máxima em 429. null = a política da Mida (3 tentativas × Retry-After).
     *   Com orçamento, cada espera é a MAIOR das indicações do Azure
     *   (retry-after-ms, Retry-After, x-ratelimit-reset-tokens/-requests) mais
     *   um jitter: no stress test de 10/09 o Retry-After dizia 30 s mas a janela
     *   de tokens só repunha aos 87 s, e a 3.ª tentativa caía outra vez em 429.
     * @param int $rateLimitMaxAttempts Pedidos HTTP no máximo quando há 429.
     * @param float|null $temperature LF-100211 (N1) — temperatura desta
     *   instância; null = a da Mida (MIDA_TEMPERATURE, 0.4). A FINE usa 0: com
     *   0.4 a mesma FINE devolvia spread/TAN diferentes entre execuções.
     * @param array|null $responseFormat LF-100211 (M1/O1) — `response_format`
     *   do pedido; a FINE usa JSON mode (`{"type": "json_object"}`, suportado
     *   em api-version 2024-10-21 no gpt-4o e no gpt-4.1). Um deployment que o
     *   recuse com 400 leva UMA nova tentativa sem ele, registada no log.
     * @param Closure(float): void|null $sleeper Espera em segundos; os testes
     *   injetam um que só regista, para não dormirem de verdade.
     */
    public function __construct(
        private readonly ?int $maxTokens = null,
        private readonly ?int $rateLimitBudgetSeconds = null,
        private readonly int $rateLimitMaxAttempts = self::MAX_ATTEMPTS,
        private readonly ?float $temperature = null,
        private readonly ?array $responseFormat = null,
        ?Closure $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) round(max(0.0, $seconds) * 1_000_000));
        };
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
            'temperature' => $this->temperature ?? (float) $cfg['temperature'],
        ];

        $formatKey = "{$endpoint}|{$deployment}|{$apiVersion}";
        if ($this->responseFormat !== null && ! isset($this->responseFormatRejected[$formatKey])) {
            $payload['response_format'] = $this->responseFormat;
        }

        if (! empty($tools)) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        $rateLimitedAttempts = 0;
        $waited = 0.0;
        while (true) {
            try {
                $response = Http::withHeaders([
                    'api-key' => $azure['api_key'],
                    'Content-Type' => 'application/json',
                ])->timeout(60)->post($url, $payload);
            } catch (ConnectionException $e) {
                Log::error('Mida Azure OpenAI connection failed', ['error' => $e->getMessage()]);

                throw new RuntimeException(self::UNREACHABLE_MESSAGE, 0, $e);
            }

            if ($response->status() === 400 && isset($payload['response_format']) && self::rejectsResponseFormat($response)) {
                Log::warning('Azure OpenAI deployment rejected response_format — retrying once without it', [
                    'deployment' => $deployment,
                    'body' => mb_substr($response->body(), 0, 500),
                ]);
                unset($payload['response_format']);
                $this->responseFormatRejected[$formatKey] = true;
                // Revisão L-3: o pedido recusado conta para o máximo de pedidos.
                $rateLimitedAttempts++;
                continue;
            }

            if ($response->status() === 429) {
                $rateLimitedAttempts++;
                if ($rateLimitedAttempts < $this->rateLimitMaxAttempts) {
                    $wait = $this->rateLimitWait($response, $rateLimitedAttempts, $waited);
                    if ($wait !== null) {
                        if ($this->rateLimitBudgetSeconds !== null) {
                            Log::warning('Azure OpenAI 429 — a aguardar capacidade', [
                                'attempt' => $rateLimitedAttempts,
                                'wait_s' => round($wait, 1),
                                'waited_s' => round($waited, 1),
                            ]);
                        }
                        ($this->sleeper)($wait);
                        $waited += $wait;
                        continue;
                    }
                }
            }

            if (! $response->successful()) {
                Log::error('Mida Azure OpenAI error', [
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 1000),
                    'rate_limited_attempts' => $rateLimitedAttempts,
                    'waited_s' => round($waited, 1),
                ]);

                if ($response->status() === 429) {
                    throw new RuntimeException($this->rateLimitBudgetSeconds !== null
                        ? self::RATE_LIMITED_MESSAGE
                        : 'O serviço de IA está sobrecarregado. Tente novamente dentro de alguns minutos.');
                }

                throw new RuntimeException('Falha ao contactar o serviço de IA (HTTP ' . $response->status() . ').');
            }

            return $this->parse($response->json());
        }
    }

    /**
     * Segundos a esperar antes de repetir um 429; null = desistir.
     *
     * Mida (sem orçamento): o comportamento de sempre — Retry-After, ou 5 s por
     * tentativa. Com orçamento (FINE, rascunho do relatório): a MAIOR indicação
     * do Azure + jitter até 1 s, para duas análises paradas no mesmo 429 não
     * voltarem juntas — se couber no que resta do orçamento.
     *
     * Revisão M-1: quando a maior indicação (a janela de tokens) já não cabe,
     * desistia-se sem uma única espera — pior do que a política da Mida, que
     * esperava o Retry-After e passava. Agora espera-se a indicação CURTA
     * (Retry-After; sem ele, a menor das indicações), limitada ao que resta,
     * desde que caiba inteira; só se desiste quando nem essa cabe.
     */
    private function rateLimitWait(Response $response, int $attempt, float $waited): ?float
    {
        if ($this->rateLimitBudgetSeconds === null) {
            return (float) max(1, (int) ($response->header('Retry-After') ?: ($attempt * 5)));
        }

        $retryAfter = self::parseDuration($response->header('retry-after-ms'), millis: true)
            ?? self::parseDuration($response->header('Retry-After'));
        $hints = array_filter([
            $retryAfter,
            self::parseDuration($response->header('x-ratelimit-reset-tokens')),
            self::parseDuration($response->header('x-ratelimit-reset-requests')),
        ], fn (?float $s) => $s !== null);

        $jitter = random_int(0, 1000) / 1000;
        $remaining = $this->rateLimitBudgetSeconds - $waited;
        // Revisão L-2: «Retry-After: 0» era levado à letra — 4 tentativas em
        // ~2 s. Cada espera tem um mínimo de 5 s × tentativa (limitado ao que
        // resta do orçamento).
        $floor = $attempt * 5.0;

        $longest = max($hints === [] ? $attempt * 10.0 : max($hints), $floor) + $jitter;
        if ($longest <= $remaining) {
            return $longest;
        }

        $shortest = $retryAfter ?? ($hints === [] ? $attempt * 10.0 : min($hints));
        if ($shortest > $remaining) {
            return null;
        }

        return min(max($shortest, $floor) + $jitter, $remaining);
    }

    /** O 400 é sobre o `response_format` (modelo/versão sem JSON mode), não outro erro qualquer. */
    private static function rejectsResponseFormat(Response $response): bool
    {
        $body = mb_strtolower($response->body());

        return str_contains($body, 'response_format') || str_contains($body, 'json_object');
    }

    /**
     * Uma duração de cabeçalho em segundos: "87", "87.5", "1m27s", "500ms",
     * "6m0s". Com $millis, um número simples está em milissegundos
     * (retry-after-ms). Datas HTTP e lixo dão null (a pista é ignorada).
     */
    public static function parseDuration(?string $value, bool $millis = false): ?float
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $n = (float) $value;

            return $n < 0 ? null : ($millis ? $n / 1000 : $n);
        }

        if (! preg_match('/^(?:(\d+(?:\.\d+)?)h)?(?:(\d+(?:\.\d+)?)m(?!s))?(?:(\d+(?:\.\d+)?)s)?(?:(\d+(?:\.\d+)?)ms)?$/i', $value, $m)) {
            return null;
        }

        $seconds = (float) ($m[1] ?? 0) * 3600
            + (float) ($m[2] ?? 0) * 60
            + (float) ($m[3] ?? 0)
            + (float) ($m[4] ?? 0) / 1000;

        return $seconds > 0 ? $seconds : null;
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
