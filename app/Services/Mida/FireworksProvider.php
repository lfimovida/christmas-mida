<?php

namespace App\Services\Mida;

use Closure;

/**
 * LF-100059 — Fireworks AI chat-completions provider for Mida (open-source
 * models: DeepSeek, GLM…).
 *
 * Fireworks speaks the OpenAI chat/completions dialect, so it is the
 * OpenAiCompatibleProvider instance wired to `services.mida.fireworks`
 * (LF-1846: the generic class now holds what used to live here):
 *
 *  - URL: `{FIREWORKS_BASE_URL}/chat/completions`, no deployment/api-version;
 *  - auth: `Authorization: Bearer`, not `api-key`;
 *  - the body names the model (`accounts/fireworks/models/…`);
 *  - timeouts come from `services.mida.fireworks`.
 *
 * The constructor takes the Azure options by name (same meaning) plus an
 * optional $modelOverride, so MidaProviderFactory can build the
 * FIREWORKS_FALLBACK_MODEL leg and a feature's MIDA_<FEATURE>_MODEL from the
 * same options.
 *
 * Stays on Azure on purpose: the embeddings (the stored vectors only match
 * Azure's embedding model). LF-100612 — the FINE extraction reads here only
 * when MIDA_FINE_PROVIDER=fireworks, with Azure as its fallback
 * (MidaProviderFactory::forFine).
 */
class FireworksProvider extends OpenAiCompatibleProvider
{
    public const NOT_CONFIGURED_MESSAGE = 'Mida (Fireworks) não está configurado.';

    public function __construct(
        ?string $modelOverride = null,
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
            modelOverride: $modelOverride,
            maxTokens: $maxTokens,
            rateLimitBudgetSeconds: $rateLimitBudgetSeconds,
            rateLimitMaxAttempts: $rateLimitMaxAttempts,
            temperature: $temperature,
            responseFormat: $responseFormat,
            sleeper: $sleeper,
            requestTimeoutSeconds: $requestTimeoutSeconds,
            responseFormatFallback: $responseFormatFallback,
            sensitiveData: $sensitiveData,
            configKey: 'services.mida.fireworks',
            providerName: 'fireworks',
            providerLabel: 'Fireworks',
        );
    }

    protected function fallbackModel(): string
    {
        return 'accounts/fireworks/models/deepseek-v4p1-flash';
    }

    protected function fallbackBaseUrl(): string
    {
        return 'https://api.fireworks.ai/inference/v1';
    }

    protected function notConfiguredMessage(): string
    {
        return self::NOT_CONFIGURED_MESSAGE;
    }
}
