<?php

namespace App\Services\Mida;

use Closure;
use RuntimeException;
use SensitiveParameter;

/**
 * LF-100059 — Fireworks AI chat-completions provider for Mida (open-source
 * models: DeepSeek, GLM…).
 *
 * Fireworks speaks the OpenAI chat/completions dialect, tools and SSE
 * streaming included, so everything that is not the address is inherited from
 * AzureOpenAIProvider: the request loop, the 429 policy, the JSON-mode
 * fallback, the turn budget, the SSE tool-call reassembly and the error
 * mapping to MidaProviderException. What differs:
 *
 *  - URL: `{FIREWORKS_BASE_URL}/chat/completions`, no deployment/api-version;
 *  - auth: `Authorization: Bearer`, not `api-key`;
 *  - the body names the model (`accounts/fireworks/models/…`);
 *  - timeouts come from `services.mida.fireworks`.
 *
 * The constructor takes the Azure options by name (same meaning) plus an
 * optional $model, so MidaProviderFactory can build the FIREWORKS_FALLBACK_MODEL
 * leg of the chain from the same options.
 *
 * Stays on Azure on purpose: CC OCR (vision) and the embeddings (the stored
 * vectors only match Azure's embedding model). LF-100612 — the FINE extraction
 * reads here by default, with Azure as its fallback (MidaProviderFactory::forFine).
 */
class FireworksProvider extends AzureOpenAIProvider
{
    public const NOT_CONFIGURED_MESSAGE = 'Mida (Fireworks) não está configurado.';

    public function __construct(
        private readonly ?string $modelOverride = null,
        ?int $maxTokens = null,
        ?int $rateLimitBudgetSeconds = null,
        int $rateLimitMaxAttempts = 3,
        ?float $temperature = null,
        ?array $responseFormat = null,
        ?Closure $sleeper = null,
        ?int $requestTimeoutSeconds = null,
        bool $responseFormatFallback = true,
        bool $sensitiveData = false,
    ) {
        parent::__construct(
            maxTokens: $maxTokens,
            rateLimitBudgetSeconds: $rateLimitBudgetSeconds,
            rateLimitMaxAttempts: $rateLimitMaxAttempts,
            temperature: $temperature,
            responseFormat: $responseFormat,
            sleeper: $sleeper,
            requestTimeoutSeconds: $requestTimeoutSeconds,
            responseFormatFallback: $responseFormatFallback,
            sensitiveData: $sensitiveData,
        );
    }

    public function name(): string
    {
        return 'fireworks';
    }

    public function model(): string
    {
        $model = trim((string) ($this->modelOverride ?? $this->fireworks()['model'] ?? ''));

        return $model !== '' ? $model : 'accounts/fireworks/models/deepseek-v4p1-flash';
    }

    protected function label(): string
    {
        return 'Fireworks';
    }

    protected function defaultTimeoutSeconds(): int
    {
        return max(1, (int) ($this->fireworks()['timeout'] ?? 60));
    }

    protected function streamTimeoutSeconds(): int
    {
        return max(1, (int) ($this->fireworks()['stream_timeout'] ?? 120));
    }

    protected function connectTimeoutSeconds(): float
    {
        return max(1.0, (float) ($this->fireworks()['connect_timeout'] ?? 10));
    }

    protected function formatKey(): string
    {
        return $this->baseUrl().'|'.$this->model();
    }

    protected function url(): string
    {
        return $this->baseUrl().'/chat/completions';
    }

    protected function headers(): array
    {
        return [
            'Authorization' => 'Bearer '.$this->apiKey(),
            'Content-Type' => 'application/json',
        ];
    }

    /** Fireworks keeps the classic chat/completions parameters, whatever the Azure deployment is. */
    protected function usesReasoningParams(): bool
    {
        return false;
    }

    protected function payload(#[SensitiveParameter] array $messages, #[SensitiveParameter] array $tools): array
    {
        return ['model' => $this->model()] + parent::payload($messages, $tools);
    }

    private function fireworks(): array
    {
        return (array) config('services.mida.fireworks', []);
    }

    private function baseUrl(): string
    {
        $this->apiKey();
        $base = rtrim(trim((string) ($this->fireworks()['base_url'] ?? '')), '/');

        return $base !== '' ? $base : 'https://api.fireworks.ai/inference/v1';
    }

    private function apiKey(): string
    {
        $key = trim((string) ($this->fireworks()['api_key'] ?? ''));
        if ($key === '') {
            throw new RuntimeException(self::NOT_CONFIGURED_MESSAGE);
        }

        return $key;
    }
}
