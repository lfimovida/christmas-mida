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

    /** LF-100211 (S3) — ligação falhada ou tempo limite; nunca o texto do cURL (traz o endpoint). */
    public const UNREACHABLE_MESSAGE = 'Não foi possível contactar o serviço de IA (a ligação falhou ou demorou demasiado) — tenta novamente dentro de instantes.';

    /** LF-100363 — o pedido passou a janela de contexto do modelo (400 context_length_exceeded). */
    public const CONTEXT_EXCEEDED_MESSAGE = 'Esta conversa ficou demasiado longa para a Mida — comece uma conversa nova para continuar.';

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
        return (string) config('services.mida.azure.deployment');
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
        $response = $this->send($this->payload($messages, $tools), streaming: false);

        return $this->parse($response->json());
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

        $response = $this->send($payload, streaming: true);

        $body = $response->toPsrResponse()->getBody();
        try {
            return $this->consume($body, $onDelta);
        } finally {
            // In particular, close immediately when privacy validation rejects
            // an emission, rather than leaving Azure generating an unused turn.
            $body->close();
        }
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
            $this->assertActive();
            $requestStartedAt = microtime(true);
            try {
                $request = Http::withHeaders($this->headers());
                if ($streaming) {
                    $request = $request->withOptions(['stream' => true]);
                }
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
                $response = $request->timeout($timeout)->post($this->url(), $payload);
            } catch (ConnectionException $e) {
                Log::error('Mida '.$this->label().' connection failed', [
                    'exception' => $e::class,
                    'streaming' => $streaming,
                    'latency_ms' => (int) round((microtime(true) - $requestStartedAt) * 1000),
                ]);
                // LF-1524 — o tempo limite foi o do prazo de quem chama, não a ligação.
                if ($this->secondsLeft() < 1) {
                    throw new MidaProviderException(self::DEADLINE_MESSAGE, 408);
                }

                throw new RuntimeException(self::UNREACHABLE_MESSAGE);
            }
            try {
                $this->assertActive();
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
                        $this->wait($wait);
                        $waited += $wait;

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

    private function assertActive(): void
    {
        if ($this->turnDeadline === null) {
            return;
        }
        $this->remainingSeconds();
        ($this->assertTurnActive)();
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
        while ($seconds > 0) {
            $this->assertActive();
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

        return rtrim((string) $azure['endpoint'], '/')."|{$azure['deployment']}|{$azure['api_version']}";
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

        return "{$endpoint}/openai/deployments/{$azure['deployment']}/chat/completions?api-version={$azure['api_version']}";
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

        $payload = [
            'messages' => $messages,
            'max_tokens' => $this->maxTokens ?? (int) $cfg['max_tokens'],
            'temperature' => $this->temperature ?? (float) $cfg['temperature'],
        ];

        if (! empty($tools)) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        return $payload;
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

    private function httpFailure(int $status, #[SensitiveParameter] string $body, bool $streaming, int $rateLimitedAttempts, float $waited, int $latencyMs): RuntimeException


    {
        Log::error('Mida '.$this->label().' error', [
            'status' => $status,
            'streaming' => $streaming,

            'rate_limited_attempts' => $rateLimitedAttempts,
            'waited_s' => round($waited, 1),
            'latency_ms' => $latencyMs,
        ]);

        if ($status === 429) {
            $message = $this->rateLimitBudgetSeconds !== null
                ? self::RATE_LIMITED_MESSAGE
                : 'O serviço de IA está sobrecarregado. Tente novamente dentro de alguns minutos.';
        } elseif ($status === 400 && self::exceedsContext($body)) {
            // LF-100363 — o pedido não cabe na janela do modelo. Repetir dá o
            // mesmo 400; só uma conversa nova (histórico vazio) volta a caber.
            $message = self::CONTEXT_EXCEEDED_MESSAGE;
        } else {
            $message = 'Falha ao contactar o serviço de IA (HTTP '.$status.').';
        }

        return new MidaProviderException($message, $status);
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

        while (! $body->eof()) {
            $this->assertActive();
            $chunk = $body->read(8192);
            $this->assertActive();
            if ($chunk === '') {
                continue;
            }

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
            'content' => $message['content'] ?? null,
            'tool_calls' => $toolCalls,
            'finish_reason' => $choice['finish_reason'] ?? '',
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
        ];
    }
}
