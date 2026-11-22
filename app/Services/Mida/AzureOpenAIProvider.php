<?php

namespace App\Services\Mida;

use App\Services\Mida\Contracts\MidaConfiguredProvider;
use App\Services\Mida\Contracts\MidaDeadlineProvider;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SensitiveParameter;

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
 *
 * Os dois caminhos passam pelo mesmo send(): falha de ligação com mensagem
 * clara, recusa do JSON mode com uma nova tentativa sem ele e a política de 429
 * desta instância (LF-100211). Sem argumentos no construtor — a Mida — a
 * política é a de sempre: 3 tentativas × Retry-After, limite de resposta e
 * temperatura de `services.mida`.
 */
class AzureOpenAIProvider implements MidaConfiguredProvider, MidaDeadlineProvider
{
    private const MAX_ATTEMPTS = 3;

    /** LF-100211 (S3) — quota por minuto esgotada mesmo depois de esperar. */
    public const RATE_LIMITED_MESSAGE = 'O serviço de IA está no limite de utilização neste momento — tenta novamente dentro de um minuto.';

    /** LF-1524 — o prazo de quem chama (a análise da FINE) acabou: o pedido não começa ou foi cortado. */
    public const DEADLINE_MESSAGE = 'A análise passou o tempo disponível no pedido ao serviço de IA — tenta novamente; se voltar a acontecer, carrega a FINE de cada oferta em separado.';

    /** LF-1524 — segundos mínimos para valer a pena começar um pedido antes do prazo. */
    public const MIN_REQUEST_SECONDS = 5;

    /** A stream that ended without its terminal frame: what arrived is not the whole answer. */
    public const TRUNCATED_STREAM_MESSAGE = 'A resposta do serviço de IA foi interrompida antes do fim.';

    /** LF-100211 (S3) — ligação falhada ou tempo limite; nunca o texto do cURL (traz o endpoint). */
    public const UNREACHABLE_MESSAGE = 'Não foi possível contactar o serviço de IA (a ligação falhou ou demorou demasiado) — tenta novamente dentro de instantes.';

    /** LF-100363 — o pedido passou a janela de contexto do modelo (400 context_length_exceeded). */
    public const CONTEXT_EXCEEDED_MESSAGE = 'Esta conversa ficou demasiado longa para a Mida — comece uma conversa nova para continuar.';

    /**
     * LF-100883 — o Azure recusou o pedido pelo filtro de conteúdo (400
     * `content_filter`, p.ex. o escudo de jailbreak dispara com «ignora as
     * instruções anteriores»). Repetir o mesmo texto dá o mesmo 400.
     */
    public const CONTENT_FILTERED_MESSAGE = 'O serviço de IA recusou este pedido pelas suas regras de conteúdo — repetir o mesmo texto dá o mesmo resultado.';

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

    /*
     * Dois prazos, um só caminho (send → timeoutSeconds → wait):
     *
     * - $deadline (LF-1524, MidaDeadlineProvider::setDeadline): o prazo de quem
     *   chama, mutável na instância — a FINE põe-no no início da análise e
     *   tira-o no fim. Um pedido sem MIN_REQUEST_SECONDS não começa, uma espera
     *   de 429 que não deixe tempo para o pedido seguinte não se faz, e um
     *   tempo limite que foi o do prazo: 408 DEADLINE_MESSAGE.
     * - $turnDeadline (Mida, withTurnBudget): o orçamento de UMA vez da Mida,
     *   numa cópia (o provider partilhado fica sem estado), com a verificação
     *   de revogação/desligar; limita também connect/read timeout e a leitura
     *   do stream, e falha com «O pedido demorou demasiado tempo».
     *
     * Ambos limitam o mesmo tempo limite HTTP: timeoutSeconds() aplica o prazo
     * de quem chama e send() o da vez por cima, por isso vale o mais curto.
     */

    /** LF-1524 — microtime até quando esta instância pode responder; null = sem prazo. */
    private ?float $deadline = null;

    private ?float $turnDeadline = null;

    /** @var Closure(): void|null */
    private ?Closure $assertTurnActive = null;

    /**
     * The turn callback revalidates the caller's sources (Mida: locks plus every
     * tool receipt, a manual receipt hashes the whole manual). Run per SSE line
     * and per curl progress tick it throttled the stream to ~15 tok/s (FON-02,
     * 28/10). It now runs at most once per interval while a call is in flight,
     * and always before the request, after the headers and at the end of the
     * stream, before its result is used. The deadline is checked every time.
     * Deltas in between stay gated by the caller (MidaChatService emits live
     * text only through emitValidated, and buffers it once receipts exist).
     */
    public const TURN_CHECK_INTERVAL_SECONDS = 1.0;

    private ?float $turnCheckedAt = null;

    /**
     * Response headers that carry the provider's request id (Fireworks:
     * x-request-id; Azure: apim-request-id / x-ms-request-id). Only the value
     * of these is logged, never any other header.
     */
    public const REQUEST_ID_HEADERS = ['x-request-id', 'apim-request-id', 'x-ms-request-id'];

    /** Server-side timing/accounting headers worth logging (Fireworks), header => log field. */
    private const SERVER_HEADERS = [
        'fireworks-server-time-to-first-token' => 'server_ttft_s',
        'fireworks-backend-server-time-to-first-token' => 'backend_ttft_s',
        'fireworks-prompt-tokens' => 'server_prompt_tokens',
        'x-ratelimit-over-limit' => 'over_limit',
    ];

    /*
     * Telemetry of the call in flight («Mida provider call», one line per
     * HTTP attempt): timings, sizes and counters only — never prompt text,
     * tool arguments, results or answers. $phase is where the call is, so a
     * call cut by the turn deadline says whether it was waiting for headers,
     * for the first token, mid-stream or in a 429 wait.
     */

    /** @var array<string, mixed> */
    private array $attempt = [];

    private int $callAttempts = 0;

    private int $callRateLimited = 0;

    private float $callWaited = 0.0;

    private string $phase = 'idle';

    /** @var array<string, mixed> */
    private array $lastCall = [];

    public function setDeadline(?float $deadline): void
    {
        $this->deadline = $deadline !== null && is_finite($deadline) ? $deadline : null;
    }

    /**
     * Segundos que faltam até ao prazo de quem chama (INF sem prazo).
     * $notBefore: o relógio nunca está antes do início do pedido + o que já se
     * esperou (com um sleeper de teste o microtime não anda).
     */
    private function secondsLeft(float $notBefore = 0.0): float
    {
        return $this->deadline === null ? INF : $this->deadline - max(microtime(true), $notBefore);
    }

    /**
     * O tempo limite deste pedido HTTP: o da instância (os hooks de
     * FireworksProvider incluídos), nunca para lá do prazo de quem chama.
     * Sem tempo para um pedido (MIN_REQUEST_SECONDS), não começa: 408.
     * O orçamento da vez da Mida limita-o ainda mais em send().
     */
    private function timeoutSeconds(bool $streaming, float $notBefore = 0.0): int
    {
        $base = $streaming ? $this->streamTimeoutSeconds() : ($this->requestTimeoutSeconds ?? $this->defaultTimeoutSeconds());
        $left = $this->secondsLeft($notBefore);
        if ($left < self::MIN_REQUEST_SECONDS) {
            Log::warning($this->label().': no time left before the caller deadline — request not started', ['seconds_left' => round($left, 1)]);

            throw new MidaProviderException(self::DEADLINE_MESSAGE, 408);
        }

        return (int) max(1, min($base, floor($left)));
    }

    /**
     * @param  int|null  $maxTokens  Limite de tokens da RESPOSTA para esta instância.
     *                               null = o da Mida (`services.mida.max_tokens`, MIDA_MAX_TOKENS, 2048).
     *                               A extração da FINE (LF-1165) precisa de muito mais: uma FINE da CGD com
     *                               vários cenários, devolvida com {value, confidence} por campo, não cabe
     *                               em 2048 tokens — chegava cortada e o JSON não descodificava.
     * @param  int|null  $rateLimitBudgetSeconds  LF-100211 (R1) — espera TOTAL
     *                                            máxima em 429. null = a política da Mida (3 tentativas × Retry-After).
     *                                            Com orçamento, cada espera é a MAIOR das indicações do Azure
     *                                            (retry-after-ms, Retry-After, x-ratelimit-reset-tokens/-requests) mais
     *                                            um jitter: no stress test de 10/09 o Retry-After dizia 30 s mas a janela
     *                                            de tokens só repunha aos 87 s, e a 3.ª tentativa caía outra vez em 429.
     * @param  int  $rateLimitMaxAttempts  Pedidos HTTP no máximo quando há 429.
     * @param  float|null  $temperature  LF-100211 (N1) — temperatura desta
     *                                   instância; null = a da Mida (MIDA_TEMPERATURE, 0.4). A FINE usa 0: com
     *                                   0.4 a mesma FINE devolvia spread/TAN diferentes entre execuções.
     * @param  array|null  $responseFormat  LF-100211 (M1/O1) — `response_format`
     *                                      do pedido; a FINE usa JSON mode (`{"type": "json_object"}`, suportado
     *                                      em api-version 2024-10-21 no gpt-4o e no gpt-4.1). Um deployment que o
     *                                      recuse com 400 leva UMA nova tentativa sem ele, registada no log.
     * @param  int|null  $requestTimeoutSeconds  LF-100447 — tempo máximo de cada
     *                                           pedido sem streaming; null = 60 s (a Mida). A FINE lida como imagens
     *                                           (até 30 páginas) demora mais do que um minuto a responder.
     * @param  Closure(float): void|null  $sleeper  Espera em segundos; os testes
     *                                              injetam um que só regista, para não dormirem de verdade.
     * @param bool $responseFormatFallback Disable retry without JSON format for bounded ticket analyses.


     */
    public function __construct(
        private readonly ?int $maxTokens = null,
        private readonly ?int $rateLimitBudgetSeconds = null,
        private readonly int $rateLimitMaxAttempts = self::MAX_ATTEMPTS,
        private readonly ?float $temperature = null,
        private readonly ?array $responseFormat = null,
        ?Closure $sleeper = null,
        private readonly ?int $requestTimeoutSeconds = null,
        private readonly bool $responseFormatFallback = true,
        private readonly bool $sensitiveData = false,
        // LF-1846 — MIDA_<FEATURE>_MODEL on Azure: another deployment for ONE feature
        // (null/empty = services.mida.azure.deployment, as before).
        private readonly ?string $deploymentOverride = null,
    ) {
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            usleep((int) round(max(0.0, $seconds) * 1_000_000));
        };
    }

    public function name(): string
    {
        return 'azure';
    }

    /** LF-100059 — the deployment is Azure's model identifier. */
    public function model(): string
    {
        $override = trim((string) $this->deploymentOverride);

        return $override !== '' ? $override : (string) config('services.mida.azure.deployment');
    }

    /** Keep the shared provider and its non-Mida consumers free of turn state. */
    public function withTurnBudget(float $deadline, Closure $assertActive): self
    {
        $provider = clone $this;
        $provider->turnDeadline = $deadline;
        $provider->assertTurnActive = $assertActive;

        return $provider;
    }

    public function chat(#[SensitiveParameter] array $messages, #[SensitiveParameter] array $tools = []): array

    {
        $this->beginCall();
        try {
            $response = $this->send($this->payload($messages, $tools), streaming: false);
            $json = $response->json();
            $result = $this->parse($json);
            $this->noteUsage(is_array($json) ? $json : [], $result['finish_reason'], count($result['tool_calls']));
            $this->finishCall('ok');

            return $result;
        } catch (\Throwable $e) {
            $this->finishCall('failed', $e);
            throw $e;
        }
    }

    /**
     * Telemetry of the last call (no content): what MidaFallbackProvider puts
     * on «Mida provider answered/failed».
     *
     * @return array<string, mixed>
     */
    public function lastCallTelemetry(): array
    {
        return $this->lastCall;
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
    public function chatStream(#[SensitiveParameter] array $messages, #[SensitiveParameter] array $tools, callable $onDelta): array
    {
        $payload = $this->payload($messages, $tools);
        $payload['stream'] = true;
        $payload['stream_options'] = ['include_usage' => true];

        $this->beginCall();
        try {
            $response = $this->send($payload, streaming: true);

            $body = $response->toPsrResponse()->getBody();
            try {
                $result = $this->consume($body, $onDelta);
            } finally {
                // In particular, close immediately when privacy validation rejects
                // an emission, rather than leaving Azure generating an unused turn.
                $body->close();
            }
            $this->finishCall('ok');

            return $result;
        } catch (\Throwable $e) {
            $this->finishCall('failed', $e);
            throw $e;
        }
    }

    // ------------------------------------------------------------ telemetry --

    private function beginCall(): void
    {
        $this->attempt = [];
        $this->callAttempts = 0;
        $this->callRateLimited = 0;
        $this->callWaited = 0.0;
        $this->phase = 'before_request';
        $this->lastCall = [];
    }

    private function beginAttempt(bool $streaming): void
    {
        $this->callAttempts++;
        $this->attempt = ['attempt' => $this->callAttempts, 'streaming' => $streaming, 'started_at' => microtime(true)];
        $this->phase = 'before_request';
    }

    /** Status, request id and server timing headers of the attempt; names fixed, values bounded. */
    private function noteHeaders(Response $response): void
    {
        $this->attempt['headers_at'] ??= microtime(true);
        $this->attempt['status'] = $response->status();
        foreach (self::REQUEST_ID_HEADERS as $name) {
            $value = (string) $response->header($name);
            if ($value !== '') {
                $this->attempt['request_id'] = substr((string) preg_replace('/[^A-Za-z0-9._:-]/', '', $value), 0, 128);
                $this->attempt['request_id_header'] = $name;
                break;
            }
        }
        foreach (self::SERVER_HEADERS as $name => $field) {
            $value = trim((string) $response->header($name));
            if ($value !== '') {
                $this->attempt[$field] = is_numeric($value) ? $value + 0 : substr((string) preg_replace('/[^a-z]/', '', strtolower($value)), 0, 8);
            }
        }
        // Transfer timings Guzzle collected (curl: DNS/connect/TLS/first byte).
        foreach ((array) $response->handlerStats() as $key => $value) {
            if (in_array($key, ['namelookup_time', 'connect_time', 'appconnect_time', 'starttransfer_time', 'total_time'], true) && is_numeric($value)) {
                $this->attempt['curl_'.$key.'_ms'] = (int) round($value * 1000);
            }
        }
        $this->phase = $this->attempt['streaming'] ? 'first_token' : 'body';
    }

    /** Token usage (incl. reasoning and cached tokens when the provider reports them) and finish reason. */
    private function noteUsage(#[SensitiveParameter] array $body, ?string $finishReason, int $toolCalls): void
    {
        $usage = is_array($body['usage'] ?? null) ? $body['usage'] : [];
        $fields = [
            'prompt_tokens' => $usage['prompt_tokens'] ?? null,
            'completion_tokens' => $usage['completion_tokens'] ?? null,
            'reasoning_tokens' => $usage['completion_tokens_details']['reasoning_tokens'] ?? null,
            'cached_tokens' => $usage['prompt_tokens_details']['cached_tokens'] ?? $usage['cached_tokens'] ?? null,
        ];
        foreach ($fields as $field => $value) {
            if (is_numeric($value)) {
                $this->attempt[$field] = (int) $value;
            }
        }
        $this->attempt['finish_reason'] = substr((string) preg_replace('/[^a-z_]/', '', (string) $finishReason), 0, 32);
        $this->attempt['tool_call_count'] = $toolCalls;
    }

    /** @return array<string, mixed> */
    private function attemptContext(string $outcome, ?\Throwable $e): array
    {
        $a = $this->attempt;
        $start = $a['started_at'] ?? null;
        $ms = static fn ($at) => is_float($at) && is_float($start) ? (int) round(($at - $start) * 1000) : null;

        $context = [
            'attempt' => $a['attempt'] ?? $this->callAttempts,
            'streaming' => $a['streaming'] ?? null,
            'outcome' => $outcome,
            'status' => $a['status'] ?? null,
            'timeout_s' => $a['timeout_s'] ?? null,
            'headers_ms' => $ms($a['headers_at'] ?? null),
            'first_frame_ms' => $ms($a['first_frame_at'] ?? null),
            'first_reasoning_ms' => $ms($a['first_reasoning_at'] ?? null),
            'first_content_ms' => $ms($a['first_content_at'] ?? null),
            'first_tool_call_ms' => $ms($a['first_tool_call_at'] ?? null),
            'end_ms' => $ms(microtime(true)),
        ];
        foreach (['frames', 'reads', 'bytes', 'max_read_gap_ms', 'content_chars', 'reasoning_chars', 'tool_call_count',
            'prompt_tokens', 'completion_tokens', 'reasoning_tokens', 'cached_tokens', 'finish_reason',
            'request_id', 'request_id_header', 'server_ttft_s', 'backend_ttft_s', 'server_prompt_tokens', 'over_limit', 'wait_s',
            'curl_namelookup_time_ms', 'curl_connect_time_ms', 'curl_appconnect_time_ms', 'curl_starttransfer_time_ms', 'curl_total_time_ms'] as $field) {
            $context[$field] = $a[$field] ?? null;
        }
        $context = array_filter($context, static fn ($v) => $v !== null);
        // Logged every time, with or without a 429 budget.
        $context['rate_limited'] = $this->callRateLimited;
        $context['rate_limit_waited_s'] = round($this->callWaited, 1);
        if ($e !== null) {
            $context['phase'] = $this->phase;
            $context['exception'] = $e::class;
            if ($e instanceof MidaProviderException) {
                $context['error_status'] = $e->status;
            }
            $context['deadline_hit'] = $this->turnDeadline !== null && microtime(true) >= $this->turnDeadline;
        }

        return $context;
    }

    private function logAttempt(string $outcome, ?\Throwable $e = null): void
    {
        $context = $this->attemptContext($outcome, $e);
        $this->lastCall = $context + ['attempts' => $this->callAttempts];
        Log::info('Mida provider call', ['provider' => $this->name(), 'model' => $this->model()] + $context);
    }

    /**
     * The final log line of a chat()/chatStream() call, plus its ONE usage row
     * (LF-1784 a; numbers only, never throws). The per-attempt lines from
     * send() (rate_limited, format_rejected) stay log-only: recording them
     * would turn one call that waited through 429s into several rows.
     */
    private function finishCall(string $outcome, ?\Throwable $e = null): void
    {
        $this->logAttempt($outcome, $e);
        MidaAiUsageRecorder::recordChat($this->name(), $this->model(), $this->lastCall);
    }

    // ------------------------------------------------------------ internals --

    /**
     * One request with the retry policy of this instance; returns a 2xx or
     * throws a user-facing RuntimeException.
     */
    private function send(#[SensitiveParameter] array $payload, bool $streaming): Response

    {
        $formatKey = $this->formatKey();
        if ($this->responseFormat !== null && ! isset($this->responseFormatRejected[$formatKey])) {
            $payload['response_format'] = $this->responseFormat;
        }

        $rateLimitedAttempts = 0;
        $waited = 0.0;
        $sendStarted = microtime(true);
        while (true) {
            $this->assertActive(force: true);
            $requestStartedAt = microtime(true);
            $this->beginAttempt($streaming);
            try {
                $request = Http::withHeaders($this->headers());
                if ($streaming) {
                    $request = $request->withOptions(['stream' => true]);
                }
                // Observation only: when the response headers arrived.
                $request = $request->withOptions(['on_headers' => function (): void {
                    $this->attempt['headers_at'] ??= microtime(true);
                }]);
                $timeout = $this->timeoutSeconds($streaming, $sendStarted + $waited);
                if ($this->turnDeadline !== null) {
                    $remaining = $this->remainingSeconds();
                    $timeout = min($timeout, $remaining);
                    $request = $request->withOptions([
                        'connect_timeout' => min($this->connectTimeoutSeconds(), $remaining),
                        'read_timeout' => min((float) $timeout, $remaining),
                        'progress' => function (...$unused): void {
                            $this->assertActive();
                        },
                    ]);
                }
                $this->attempt['timeout_s'] = $timeout;
                $this->phase = 'headers';
                $response = $request->timeout($timeout)->post($this->url(), $payload);
                $this->noteHeaders($response);
            } catch (ConnectionException $e) {
                Log::error('Mida '.$this->label().' connection failed', [
                    'exception' => $e::class,
                    'streaming' => $streaming,
                    'phase' => $this->phase,
                    'latency_ms' => (int) round((microtime(true) - $requestStartedAt) * 1000),
                ]);
                // LF-1524 — o tempo limite foi o do prazo de quem chama, não a ligação.
                if ($this->secondsLeft() < 1) {
                    throw new MidaProviderException(self::DEADLINE_MESSAGE, 408);
                }

                throw new RuntimeException(self::UNREACHABLE_MESSAGE);
            }
            try {
                $this->assertActive(force: true);
            } catch (\Throwable $e) {
                $response->toPsrResponse()->getBody()->close();
                throw $e;

            }

            // An error body on a streaming request is a normal JSON body; the
            // stream never started, so reading it whole is safe.
            if ($this->responseFormatFallback && $response->status() === 400 && isset($payload['response_format']) && self::rejectsResponseFormat($response)) {
                Log::warning($this->label().' deployment rejected response_format — retrying once without it', [
                    'deployment' => $this->model(),

                ]);
                $this->logAttempt('format_rejected');
                unset($payload['response_format']);
                $this->responseFormatRejected[$formatKey] = true;
                // Revisão L-3: o pedido recusado conta para o máximo de pedidos.
                $rateLimitedAttempts++;
                if ($this->turnDeadline !== null) {
                    $response->toPsrResponse()->getBody()->close();
                }


                continue;
            }

            if ($response->status() === 429) {
                $rateLimitedAttempts++;
                $this->callRateLimited++;
                if ($rateLimitedAttempts < $this->rateLimitMaxAttempts) {
                    $wait = $this->rateLimitWait($response, $rateLimitedAttempts, $waited);
                    // LF-1524 — a espera e o pedido a seguir têm de caber no prazo de quem chama.
                    if ($wait !== null && $wait + self::MIN_REQUEST_SECONDS > $this->secondsLeft($sendStarted + $waited)) {
                        Log::warning($this->label().' 429 — no time left before the caller deadline to wait', [
                            'wait_s' => round($wait, 1), 'seconds_left' => round($this->secondsLeft($sendStarted + $waited), 1),
                        ]);

                        // O prazo, não a quota, é o que impede a espera: quem chama distingue-o.
                        throw new MidaProviderException(self::DEADLINE_MESSAGE, 408);
                    }
                    if ($wait !== null) {
                        if ($this->rateLimitBudgetSeconds !== null) {
                            Log::warning($this->label().' 429 — a aguardar capacidade', [
                                'attempt' => $rateLimitedAttempts,
                                'wait_s' => round($wait, 1),
                                'waited_s' => round($waited, 1),
                            ]);
                        }
                        if ($this->turnDeadline !== null) {
                            $response->toPsrResponse()->getBody()->close();
                        }
                        $this->attempt['wait_s'] = round($wait, 1);
                        $this->logAttempt('rate_limited');
                        $this->phase = 'rate_limit_wait';
                        $this->wait($wait);
                        $waited += $wait;
                        $this->callWaited = $waited;

                        continue;
                    }
                }
            }

            if (! $response->successful()) {
                throw $this->httpFailure($response->status(), $response->body(), $streaming, $rateLimitedAttempts, $waited, (int) round((microtime(true) - $requestStartedAt) * 1000));
            }

            return $response;
        }
    }

    private function remainingSeconds(): float
    {
        $remaining = ($this->turnDeadline ?? INF) - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.');
        }

        return $remaining;
    }

    private function assertActive(bool $force = false): void
    {
        if ($this->turnDeadline === null) {
            return;
        }
        $this->remainingSeconds();
        $now = microtime(true);
        if ($force || $this->turnCheckedAt === null || $now - $this->turnCheckedAt >= self::TURN_CHECK_INTERVAL_SECONDS) {
            // Stamped before the call: a callback that throws is checked again next time.
            $this->turnCheckedAt = null;
            ($this->assertTurnActive)();
            $this->turnCheckedAt = microtime(true);
        }
        $this->remainingSeconds();
    }

    private function wait(float $seconds): void
    {
        if ($this->turnDeadline === null) {
            ($this->sleeper)($seconds);

            return;
        }
        $this->assertActive();
        if ($seconds >= $this->remainingSeconds()) {
            throw new RuntimeException('O pedido demorou demasiado tempo. Tente uma pergunta mais simples.');
        }
        // A client disconnect or source revocation must also stop a retry wait.
        // Idle time: every slice checks (the throttle is for frames).
        while ($seconds > 0) {
            $this->assertActive(force: true);
            $slice = min(0.1, $seconds);
            ($this->sleeper)($slice);
            $seconds -= $slice;
        }
        $this->assertActive();
    }

    /**
     * LF-100059 — the hooks below are what FireworksProvider changes; the
     * request loop, 429 policy, JSON-mode fallback and SSE assembly are shared.
     */
    protected function label(): string
    {
        return 'Azure OpenAI';
    }

    protected function defaultTimeoutSeconds(): int
    {
        return 60;
    }

    protected function streamTimeoutSeconds(): int
    {
        return 120;
    }

    protected function connectTimeoutSeconds(): float
    {
        return 10.0;
    }

    /** Identifies the endpoint+model that rejected `response_format` in this instance. */
    protected function formatKey(): string
    {
        [, $azure] = $this->config();

        return rtrim((string) $azure['endpoint'], '/').'|'.$this->model()."|{$azure['api_version']}";
    }

    private function config(): array
    {
        $cfg = config('services.mida');
        $azure = $cfg['azure'];

        if (empty($azure['endpoint']) || empty($azure['api_key'])) {
            throw new RuntimeException('Mida (Azure OpenAI) não está configurado.');
        }

        return [$cfg, $azure];
    }

    protected function url(): string
    {
        [, $azure] = $this->config();

        $endpoint = rtrim((string) $azure['endpoint'], '/');

        return "{$endpoint}/openai/deployments/{$this->model()}/chat/completions?api-version={$azure['api_version']}";
    }

    protected function headers(): array
    {
        [, $azure] = $this->config();

        return [
            'api-key' => $azure['api_key'],
            'Content-Type' => 'application/json',
        ];
    }

    protected function payload(#[SensitiveParameter] array $messages, #[SensitiveParameter] array $tools): array

    {
        $cfg = config('services.mida');

        $maxTokens = $this->maxTokens ?? (int) $cfg['max_tokens'];
        $payload = ['messages' => $messages];
        if ($this->usesReasoningParams()) {
            // LF-101015: the budget also pays for the model's reasoning, so never below 4096.
            $payload['max_completion_tokens'] = max(4096, $maxTokens);
        } else {
            $payload['max_tokens'] = $maxTokens;
            $payload['temperature'] = $this->temperature ?? (float) $cfg['temperature'];
        }

        if (! empty($tools)) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        return $payload;
    }

    /** Azure's 400 when its content filter (incl. the jailbreak shield) refuses the prompt. */
    private static function contentFiltered(#[SensitiveParameter] string $body): bool
    {
        $error = json_decode($body, true)['error'] ?? null;

        return is_array($error) && (($error['code'] ?? null) === 'content_filter'
            || ($error['innererror']['code'] ?? null) === 'ResponsibleAIPolicyViolation');
    }

    /**
     * LF-101015 — gpt-5 / o-series deployments take `max_completion_tokens` and no
     * temperature (HTTP 400 otherwise). `auto` decides by the deployment name.
     */
    protected function usesReasoningParams(): bool
    {
        $setting = strtolower(trim((string) config('services.mida.azure.reasoning_params', 'auto')));
        if (in_array($setting, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($setting, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        // The deployment actually called (LF-1846: MIDA_<FEATURE>_MODEL may name another one).
        return (bool) preg_match('/^(gpt-5|o[1-9])/i', $this->model());
    }

    /** Azure's `error.code` when prompt + max_tokens exceed the model's window. */
    private static function exceedsContext(#[SensitiveParameter] string $body): bool
    {
        $code = json_decode($body, true)['error']['code'] ?? null;

        // LF-100059 — Fireworks answers the same 400 without Azure's code, only
        // with the OpenAI-style message («… maximum context length …»).
        return $code === 'context_length_exceeded' || str_contains($body, 'context_length_exceeded')
            || str_contains(mb_strtolower($body), 'maximum context length');
    }

    /** Content-filter categories whose flag may be logged (names only, never text). */
    private const FILTER_CATEGORIES = ['hate', 'sexual', 'violence', 'self_harm', 'profanity', 'jailbreak', 'indirect_attack', 'protected_material_text', 'protected_material_code', 'custom_blocklists'];

    /**
     * LF-100895 — what of a failed response may be logged: the error code, the
     * inner error code and the names of the content filters that fired. A code
     * is kept only when it looks like an identifier, so free text (the message,
     * an echoed prompt) can never ride along.
     *
     * @return array{code: ?string, inner_code: ?string, filtered: list<string>}
     */
    public static function safeErrorCodes(#[SensitiveParameter] string $body): array
    {
        $error = json_decode($body, true)['error'] ?? null;
        $error = is_array($error) ? $error : [];
        $identifier = static fn ($value) => is_string($value) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $value) === 1 ? $value : null;
        $inner = is_array($error['innererror'] ?? null) ? $error['innererror'] : [];
        $results = is_array($inner['content_filter_result'] ?? null) ? $inner['content_filter_result'] : [];

        $filtered = [];
        foreach (self::FILTER_CATEGORIES as $category) {
            $result = $results[$category] ?? null;
            if (is_array($result) && (($result['filtered'] ?? false) === true || ($result['detected'] ?? false) === true)) {
                $filtered[] = $category;
            }
        }

        return [
            'code' => $identifier($error['code'] ?? null),
            'inner_code' => $identifier($inner['code'] ?? null),
            'filtered' => $filtered,
        ];
    }

    private function httpFailure(int $status, #[SensitiveParameter] string $body, bool $streaming, int $rateLimitedAttempts, float $waited, int $latencyMs): RuntimeException


    {
        // LF-100895 — the body stays out of the log (it can echo the prompt);
        // only the provider's machine codes and which filters fired go in, so a
        // 400 can be told apart: content filter, bad request, context.
        $codes = self::safeErrorCodes($body);
        Log::error('Mida '.$this->label().' error', array_filter([
            'status' => $status,
            'streaming' => $streaming,

            'rate_limited_attempts' => $rateLimitedAttempts,
            'waited_s' => round($waited, 1),
            'latency_ms' => $latencyMs,
            'error_code' => $codes['code'],
            'inner_error_code' => $codes['inner_code'],
            'filtered' => $codes['filtered'],
        ], fn ($value) => $value !== null && $value !== []));

        if ($status === 429) {
            $message = $this->rateLimitBudgetSeconds !== null
                ? self::RATE_LIMITED_MESSAGE
                : 'O serviço de IA está sobrecarregado. Tente novamente dentro de alguns minutos.';
        } elseif ($status === 400 && self::contentFiltered($body)) {
            $message = self::CONTENT_FILTERED_MESSAGE;
        } elseif ($status === 400 && self::exceedsContext($body)) {
            // LF-100363 — o pedido não cabe na janela do modelo. Repetir dá o
            // mesmo 400; só uma conversa nova (histórico vazio) volta a caber.
            $message = self::CONTEXT_EXCEEDED_MESSAGE;
        } else {
            $message = 'Falha ao contactar o serviço de IA (HTTP '.$status.').';
        }

        return new MidaProviderException($message, $status, $codes['inner_code'] ?? $codes['code']);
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

    /**
     * Read the SSE body incrementally and assemble the turn.
     *
     * @param  \Psr\Http\Message\StreamInterface  $body
     */
    private function consume(#[SensitiveParameter] $body, callable $onDelta): array
    {
        $buffer = '';
        $content = '';
        $finishReason = 'stop';
        $usage = [];
        /** @var array<int, array{id: string, name: string, arguments: string}> $toolCalls */
        $toolCalls = [];
        // Azure and Fireworks end a stream with `data: [DONE]`, after a chunk
        // carrying finish_reason. EOF before either is a cut connection: the
        // text or the tool call so far is partial and must not be used.
        $done = false;
        $finished = false;

        $this->attempt += ['frames' => 0, 'reads' => 0, 'bytes' => 0, 'max_read_gap_ms' => 0, 'content_chars' => 0, 'reasoning_chars' => 0];
        $lastReadAt = $this->attempt['headers_at'] ?? microtime(true);

        while (! $body->eof() || $buffer !== '') {
            $this->assertActive();
            $chunk = $body->eof() ? '' : $body->read(8192);
            $this->assertActive();
            if ($body->eof() && $buffer !== '' && ! str_ends_with($buffer, "\n")) {
                // The last line may arrive without its newline.
                $chunk .= "\n";
            }
            if ($chunk === '') {
                if ($body->eof()) {
                    break;
                }

                continue;
            }
            // Read cadence: a large gap with many bytes per read is buffering.
            $now = microtime(true);
            $this->attempt['reads']++;
            $this->attempt['bytes'] += strlen($chunk);
            $this->attempt['max_read_gap_ms'] = max($this->attempt['max_read_gap_ms'], (int) round(($now - $lastReadAt) * 1000));
            $lastReadAt = $now;

            $buffer .= $chunk;

            // SSE frames are separated by a blank line, but Azure sends one
            // `data:` line per frame, so splitting on newlines is enough and
            // avoids holding a frame back waiting for its terminator.
            while (($newline = strpos($buffer, "\n")) !== false) {
                $this->assertActive();
                $line = trim(substr($buffer, 0, $newline));
                $buffer = substr($buffer, $newline + 1);

                if ($line === '' || ! str_starts_with($line, 'data:')) {
                    continue;
                }

                $data = trim(substr($line, 5));
                if ($data === '[DONE]') {
                    $done = true;

                    continue;
                }
                if ($data === '') {
                    continue;
                }
                $this->attempt['frames']++;
                $this->attempt['first_frame_at'] ??= microtime(true);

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

                $delta = $choice['delta'] ?? [];
                if (! empty($choice['finish_reason'])) {
                    $finishReason = $choice['finish_reason'];
                    $finished = true;
                } elseif (self::contentParts($delta['content'] ?? null)['text'] !== '' || ! empty($delta['tool_calls'])) {
                    // More of the answer after a finish_reason (a tool call
                    // streamed after «stop»): only a later terminal frame closes it.
                    $finished = false;
                }

                // DeepSeek on Fireworks streams its hidden reasoning as
                // reasoning_content: only its size is noted, it is not used.
                // LF-101073: Mistral Large streams `content` as a list of parts
                // («thinking», then «text»); one frame can carry both, so the text
                // part of that frame is the first word of the answer.
                $parts = self::contentParts($delta['content'] ?? null);
                $reasoning = $delta['reasoning_content'] ?? $delta['reasoning'] ?? null;
                $reasoning = (is_string($reasoning) ? $reasoning : '') . $parts['thinking'];
                if ($reasoning !== '') {
                    $this->attempt['first_reasoning_at'] ??= microtime(true);
                    $this->attempt['reasoning_chars'] += mb_strlen($reasoning);
                    $this->phase = 'stream';
                }

                $text = $parts['text'];
                if ($text !== '') {
                    $this->attempt['first_content_at'] ??= microtime(true);
                    $this->attempt['content_chars'] += mb_strlen($text);
                    $this->phase = 'stream';
                    $content .= $text;
                    $onDelta($text);
                }

                if (! empty($delta['tool_calls'])) {
                    $this->attempt['first_tool_call_at'] ??= microtime(true);
                    $this->phase = 'stream';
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

        // The whole stream was read under throttled checks: validate once more
        // before anything assembled from it is returned.
        $this->assertActive(force: true);
        if (! $done && ! $finished) {
            throw new MidaProviderException(self::TRUNCATED_STREAM_MESSAGE, 502);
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
        $this->noteUsage(['usage' => $usage], $finishReason, count($assembled));

        return [
            'content' => $content !== '' ? $content : null,
            'tool_calls' => $assembled,
            'finish_reason' => $finishReason,
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
        ];
    }

    private function parse(#[SensitiveParameter] array $body): array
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
            // LF-101073: a list of parts (Mistral Large) is its «text» parts; the reasoning is dropped.
            'content' => is_array($message['content'] ?? null)
                ? (($text = self::contentParts($message['content'])['text']) !== '' ? $text : null)
                : ($message['content'] ?? null),
            'tool_calls' => $toolCalls,
            'finish_reason' => $choice['finish_reason'] ?? '',
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
        ];
    }

    /**
     * LF-101073 — `content` as the OpenAI dialect allows it: a string, or a list
     * of parts. Parts of type «text» are the answer; «thinking» parts (Mistral
     * Large, each with its own list of text parts) are reasoning, never shown.
     * Anything else (images, unknown types) is ignored.
     *
     * @return array{text: string, thinking: string}
     */
    private static function contentParts(mixed $content): array
    {
        if (is_string($content)) {
            return ['text' => $content, 'thinking' => ''];
        }
        $text = '';
        $thinking = '';
        foreach (is_array($content) ? $content : [] as $part) {
            if (! is_array($part)) {
                continue;
            }
            if (($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            } elseif (($part['type'] ?? null) === 'thinking') {
                $inner = $part['thinking'] ?? null;
                foreach (is_string($inner) ? [['text' => $inner]] : (is_array($inner) ? $inner : []) as $piece) {
                    $thinking .= is_array($piece) && is_string($piece['text'] ?? null) ? $piece['text'] : '';
                }
            }
        }

        return ['text' => $text, 'thinking' => $thinking];
    }
}
