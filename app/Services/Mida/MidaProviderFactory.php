<?php

namespace App\Services\Mida;

use App\Services\Mida\Contracts\MidaConfiguredProvider;
use App\Services\Mida\Contracts\MidaProvider;
use InvalidArgumentException;

/**
 * LF-100059 — which AI provider answers each AI consumer.
 *
 * Every class that talks to a model is listed in CONSUMERS with the feature
 * whose switch it follows (MidaProviderConsumersTest and
 * MidaProviderConsumerGuardTest hold it to that):
 *
 *  - chat           MIDA_AI_PROVIDER (legacy MIDA_PROVIDER), default azure.
 *                   ONLY the Mida chat (MidaChatService).
 *  - email_summary  MIDA_EMAIL_SUMMARY_PROVIDER, default azure: the email
 *                   summaries and the per-process email summary.
 *  - ticket_drafts  MIDA_TICKET_DRAFTS_PROVIDER, default azure.
 *  - fine           MIDA_FINE_PROVIDER, default azure (LF-100612, André 05/11): FINE
 *                   extraction only, built by forFine() — Fireworks first and
 *                   Azure when Fireworks fails, decided by FineExtractionService.
 *  - azure_only     no switch, always Azure: FINE report, CC
 *                   OCR, the real-estate writers (CPCV clause, listing text),
 *                   the embeddings and the live evals.
 *
 * The bare MidaProvider binding is Azure: a service that injects the contract
 * without being declared here never follows the chat's switch.
 *
 * `fireworks` builds a MidaFallbackProvider: FIREWORKS_MODEL, then
 * FIREWORKS_FALLBACK_MODEL (if set and different), then Azure only when
 * MIDA_AI_FALLBACK_AZURE=true and Azure is configured (after a provider
 * failure, never after a missing key). Anything else (empty, `azure`, a typo)
 * is Azure — the behaviour before this card. A missing key is an error on the
 * provider that was chosen; it never moves the call to the other one.
 *
 * $options are AzureOpenAIProvider's named constructor arguments (maxTokens,
 * temperature, responseFormat…) and apply to every leg of the chain.
 */
final class MidaProviderFactory
{
    /** A feature with no switch: always Azure. */
    public const AZURE_ONLY = 'azure_only';

    /** feature => the config key of its switch (null = no switch, Azure). */
    public const FEATURES = [
        'chat' => 'services.mida.provider',
        'email_summary' => 'services.mida.email_summary_provider',
        'ticket_drafts' => 'services.mida.ticket_drafts_provider',
        'fine' => 'services.mida.fine_provider',
        self::AZURE_ONLY => null,
    ];

    /**
     * Every AI consumer => its feature. A new class that resolves a provider
     * must be added here (MidaProviderConsumerGuardTest fails otherwise), and
     * anything but `azure_only` needs a decision: client data leaves Azure.
     *
     * Real-estate writers are `azure_only`, not a switch of their own: the
     * CPCV clause carries the deal (prices, conditions, the brief on the
     * parties) and the listing text the house; a pinned Azure has no
     * configuration path to a provider nobody checked, while a new env would
     * be one more value to get wrong. Moving them is a code change + review.
     */
    public const CONSUMERS = [
        \App\Services\Mida\MidaChatService::class => 'chat',
        \App\Services\ProcessEmail\EmailAiSummarizer::class => 'email_summary',
        \App\Services\ProcessEmail\ProcessEmailSummarizer::class => 'email_summary',
        \App\Services\Tickets\MidaTicketSuggestionService::class => 'ticket_drafts',
        // LF-100456 — the lost-email triage: subject + sender name/domain and the
        // candidates' holder names. Azure, like the rest; moving it is a decision.
        \App\Services\ProcessEmail\EmailTriageSuggester::class => self::AZURE_ONLY,
        \App\Services\RealEstateCpcvClauseWriter::class => self::AZURE_ONLY,
        \App\Services\RealEstateListingTextWriter::class => self::AZURE_ONLY,
        // LF-100612 (André, 04/11) — FINEs may go to Fireworks, after the
        // benchmark on 9 real FINEs; Azure stays as the fallback.
        \App\Services\Fine\FineExtractionService::class => 'fine',
        \App\Services\Fine\FineReportWriter::class => self::AZURE_ONLY,
        \App\Services\CitizenCard\CitizenCardExtractionService::class => self::AZURE_ONLY,
        \App\Services\CitizenCard\CitizenCardReader::class => self::AZURE_ONLY,
        // LF-1661 D1 b) (André, 10/11) — images sent in the Mida chat are read by Azure vision.
        \App\Services\Mida\Attachments\AzureMidaImageReader::class => self::AZURE_ONLY,
        // LF-1676 — the Real Vida page text Mida reads to pick the next link.
        // It used the bare binding (Azure) already; declared, not moved.
        \App\Services\Mida\Browser\MidaBrowser::class => self::AZURE_ONLY,
        // LF-100716 — o juízo «útil para a L&F?» antes de uma corrida na web
        // inteira: só o pedido da pessoa (nunca texto de páginas). Azure, como o resto.
        \App\Services\Mida\Browser\MidaBrowserJudge::class => self::AZURE_ONLY,
        // LF-1656 — faturas, recibos e extratos da empresa (texto/OCR), para o
        // pacote mensal da contabilidade. Azure, como o resto; mudar é uma decisão.
        \App\Services\Accounting\AccountingDocumentReader::class => self::AZURE_ONLY,
        \App\Services\Mida\MidaEmbedder::class => self::AZURE_ONLY,
        \App\Console\Commands\MidaEvalCommand::class => self::AZURE_ONLY,
        // LF-1558 — the Marketing Studio's image model (images/generations and
        // images/edits); the prompt can carry a house's data and its photo.
        \App\Services\MarketingStudio\AzureOpenAIImageGenerator::class => self::AZURE_ONLY,
    ];

    public static function forFeature(string $feature, array $options = []): MidaConfiguredProvider
    {
        if (! array_key_exists($feature, self::FEATURES)) {
            throw new InvalidArgumentException("Unknown Mida AI feature [{$feature}].");
        }
        $key = self::FEATURES[$feature];

        return $key === null
            ? new AzureOpenAIProvider(...$options)
            : self::make((string) config($key, 'azure'), $options);
    }

    /**
     * The provider for a declared consumer. A fake the tests bound to
     * MidaProvider (anything that is not a real, configured provider) is kept
     * as is; a real one is replaced by the consumer's feature.
     */
    /**
     * LF-100612 — the FINE extraction's providers: [the one that reads, the one
     * that reads again when it fails (or null)].
     *
     * MIDA_FINE_PROVIDER=fireworks (opt-in; azure is the default) with FIREWORKS_API_KEY set:
     * [Fireworks, Azure] — Azure only when it is configured. Anything else
     * (`azure`, the default, a typo, no Fireworks key): [Azure, null], the behaviour before
     * this card. Unlike make(), a missing Fireworks key moves the FINE to Azure:
     * the FINE is a GC waiting on a dialog, not a chat that can say «not configured».
     *
     * The fallback is not a MidaFallbackProvider leg: a cut answer, an invalid
     * JSON or a timeout are failures only FineExtractionService can see.
     *
     * @return array{0: MidaConfiguredProvider, 1: ?MidaConfiguredProvider}
     */
    public static function forFine(array $azureOptions, array $fireworksOptions): array
    {
        $choice = strtolower(trim((string) config(self::FEATURES['fine'], 'fireworks')));
        $fireworksKey = trim((string) config('services.mida.fireworks.api_key', ''));
        if ($choice !== 'fireworks' || $fireworksKey === '') {
            return [new AzureOpenAIProvider(...$azureOptions), null];
        }

        $azure = filled(config('services.mida.azure.endpoint')) && filled(config('services.mida.azure.api_key'))
            ? new AzureOpenAIProvider(...$azureOptions)
            : null;

        return [new FireworksProvider(...$fireworksOptions), $azure];
    }

    public static function forConsumer(string $consumer, MidaProvider $injected, array $options = []): MidaProvider
    {
        if (! array_key_exists($consumer, self::CONSUMERS)) {
            throw new InvalidArgumentException("{$consumer} is not a declared Mida AI consumer (MidaProviderFactory::CONSUMERS).");
        }

        return $injected instanceof MidaConfiguredProvider
            ? self::forFeature(self::CONSUMERS[$consumer], $options)
            : $injected;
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
