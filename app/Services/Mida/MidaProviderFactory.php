<?php

namespace App\Services\Mida;

use App\Services\Mida\Contracts\MidaConfiguredProvider;

/**
 * LF-100059 — which AI provider answers each TEXT-ONLY feature.
 *
 *  - chat           MIDA_AI_PROVIDER (legacy MIDA_PROVIDER), default azure
 *  - email_summary  MIDA_EMAIL_SUMMARY_PROVIDER, default azure
 *  - ticket_drafts  MIDA_TICKET_DRAFTS_PROVIDER, default azure
 *
 * `fireworks` builds a MidaFallbackProvider: FIREWORKS_MODEL, then
 * FIREWORKS_FALLBACK_MODEL (if set and different), then Azure only when
 * MIDA_AI_FALLBACK_AZURE=true and Azure is configured. Anything else
 * (empty, `azure`, a typo) is Azure — the behaviour before this card.
 *
 * $options are AzureOpenAIProvider's named constructor arguments (maxTokens,
 * temperature, responseFormat…) and apply to every leg of the chain.
 *
 * Not here on purpose: FINE extraction, the FINE report, CC OCR and the
 * embeddings build AzureOpenAIProvider / MidaEmbedder directly.
 */
final class MidaProviderFactory
{
    public const FEATURES = [
        'chat' => 'services.mida.provider',
        'email_summary' => 'services.mida.email_summary_provider',
        'ticket_drafts' => 'services.mida.ticket_drafts_provider',
    ];

    public static function forFeature(string $feature, array $options = []): MidaConfiguredProvider
    {
        $key = self::FEATURES[$feature] ?? self::FEATURES['chat'];

        return self::make((string) config($key, 'azure'), $options);
    }

    public static function make(string $provider, array $options = []): MidaConfiguredProvider
    {
        if (strtolower(trim($provider)) !== 'fireworks') {
            return new AzureOpenAIProvider(...$options);
        }

        $fireworks = (array) config('services.mida.fireworks', []);
        $legs = [$primary = new FireworksProvider(...$options)];

        $fallbackModel = trim((string) ($fireworks['fallback_model'] ?? ''));
        if ($fallbackModel !== '' && $fallbackModel !== $primary->model()) {
            $legs[] = new FireworksProvider(...['modelOverride' => $fallbackModel] + $options);
        }

        if (config('services.mida.fallback_azure') === true
            && filled(config('services.mida.azure.endpoint')) && filled(config('services.mida.azure.api_key'))) {
            $legs[] = new AzureOpenAIProvider(...$options);
        }

        return new MidaFallbackProvider($legs);
    }
}
