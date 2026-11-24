<?php

namespace App\Services\Mida;

use Closure;
use RuntimeException;
use SensitiveParameter;

/**
 * LF-1846 — a chat-completions provider for any host that speaks the OpenAI
 * dialect (tools and SSE streaming included): base URL + key + model.
 *
 * Everything that is not the address is inherited from AzureOpenAIProvider
 * (request loop, 429 policy, JSON-mode fallback, turn budget, SSE reassembly,
 * error mapping to MidaProviderException). What differs:
 *
 *  - URL: `{base_url}/chat/completions`, no deployment/api-version;
 *  - auth: `Authorization: Bearer`;
 *  - the body names the model;
 *  - base URL, key, default model and timeouts come from one config block
 *    (configKey()): `services.mida.fireworks`, `.mistral` or
 *    `.openai_compatible`.
 *
 * FireworksProvider is the instance for Fireworks (its constants and messages
 * stay as they were); Mistral and a free `openai_compatible` host are plain
 * instances of this class, built by MidaProviderFactory::leg(). $modelOverride
 * is MIDA_<FEATURE>_MODEL: two features on the same host may use two models.
 * Keys live only in env (config), one per host.
 */
class OpenAiCompatibleProvider extends AzureOpenAIProvider
{
    /** @param  string  $configKey  config block with api_key, base_url, model, timeouts */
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
        private readonly string $configKey = 'services.mida.openai_compatible',
        private readonly string $providerName = 'openai_compatible',
        private readonly string $providerLabel = 'OpenAI-compatível',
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
        return $this->providerName;
    }

    public function model(): string
    {
        $model = trim((string) ($this->modelOverride ?? ''));
        if ($model === '') {
            $model = trim((string) ($this->settings()['model'] ?? ''));
        }

        return $model !== '' ? $model : $this->fallbackModel();
    }

    /** The model when neither the override nor the config names one. */
    protected function fallbackModel(): string
    {
        return '';
    }

    /** The base URL when the config block has none. */
    protected function fallbackBaseUrl(): string
    {
        return '';
    }

    protected function notConfiguredMessage(): string
    {
        return "Mida ({$this->providerLabel}) não está configurado.";
    }

    protected function label(): string
    {
        return $this->providerLabel;
    }

    protected function defaultTimeoutSeconds(): int
    {
        return max(1, (int) ($this->settings()['timeout'] ?? 60));
    }

    protected function streamTimeoutSeconds(): int
    {
        return max(1, (int) ($this->settings()['stream_timeout'] ?? 120));
    }

    protected function connectTimeoutSeconds(): float
    {
        return max(1.0, (float) ($this->settings()['connect_timeout'] ?? 10));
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

    /**
     * LF-101015 — Fireworks, Mistral and the free OpenAI-compatible host keep the
     * classic chat/completions parameters, whatever the Azure deployment is.
     */
    protected function usesReasoningParams(): bool
    {
        return false;
    }

    protected function payload(#[SensitiveParameter] array $messages, #[SensitiveParameter] array $tools): array
    {
        return ['model' => $this->model()] + parent::payload($messages, $tools);
    }

    private function settings(): array
    {
        return (array) config($this->configKey, []);
    }

    private function baseUrl(): string
    {
        $this->apiKey();
        $base = rtrim(trim((string) ($this->settings()['base_url'] ?? '')), '/');
        $base = $base !== '' ? $base : $this->fallbackBaseUrl();
        if ($base === '') {
            throw new RuntimeException($this->notConfiguredMessage());
        }

        return $base;
    }

    private function apiKey(): string
    {
        $key = trim((string) ($this->settings()['api_key'] ?? ''));
        if ($key === '') {
            throw new RuntimeException($this->notConfiguredMessage());
        }

        return $key;
    }
}
