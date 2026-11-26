<?php

namespace App\Services\Mida;

use App\Services\Mida\Contracts\MidaConfiguredProvider;
use App\Services\Mida\Contracts\MidaProvider;
use InvalidArgumentException;

/**
 * LF-100059 / LF-1846 — which AI provider AND model answers each AI consumer.
 *
 * Every class that talks to a model is listed in CONSUMERS with the feature
 * whose settings it follows (MidaProviderConsumersTest, MidaProviderConsumerGuardTest
 * and MidaFeatureSettingsTest hold it to that). Each feature has three settings
 * (config/services.php, all through EnvDefault::get):
 *
 *   MIDA_<FEATURE>_PROVIDER  azure | fireworks | mistral | openai_compatible
 *   MIDA_<FEATURE>_MODEL     empty = the provider's own default (Azure: the
 *                            deployment, MIDA_AZURE_DEPLOYMENT)
 *   MIDA_<FEATURE>_FALLBACK  none (default) | another provider
 *
 *  - chat            MIDA_AI_PROVIDER (legacy MIDA_PROVIDER) — ONLY MidaChatService.
 *  - email_summary   MIDA_EMAIL_SUMMARY_*: email summaries and the per-process summary.
 *  - ticket_drafts   MIDA_TICKET_DRAFTS_*.
 *  - fine            MIDA_FINE_* (LF-100612): FINE extraction, built by forFine() —
 *                    the chosen provider first, Azure when it fails (FALLBACK
 *                    defaults to azure here, as before LF-1846). With Azure
 *                    first, FALLBACK=mistral|fireworks|… reads again (LF-101134).
 *  - triage          MIDA_TRIAGE_*: the lost-email triage (LF-100456).
 *  - real_estate_text MIDA_REAL_ESTATE_TEXT_*: CPCV clause + listing text.
 *  - fine_report     MIDA_FINE_REPORT_*: the FINE report draft.
 *  - browser         MIDA_BROWSER_*: the page text Mida reads to pick a link, and the judge.
 *  - vision_cc       MIDA_VISION_CC_*: Citizen Card reading (images).
 *  - vision_accounting MIDA_VISION_ACCOUNTING_*: invoices/receipts/statements.
 *  - embeddings, images: settings are declared and resolvable (settings()),
 *    but their clients (MidaEmbedder, AzureOpenAIImageGenerator) only speak
 *    Azure today: another value is NOT acted on until a client exists.
 *  - azure_only      the live evals and the bare MidaProvider binding: always Azure.
 *
 * Defaults reproduce the behaviour before LF-1846 exactly: the four older
 * switches keep their env names, every new feature is Azure with no fallback.
 *
 * The bare MidaProvider binding is Azure: a service that injects the contract
 * without being declared here never follows the chat's switch.
 *
 * `fireworks` builds a MidaFallbackProvider: the feature's model (or
 * FIREWORKS_MODEL), then FIREWORKS_FALLBACK_MODEL (if set and different), then
 * Azure only when MIDA_AI_FALLBACK_AZURE=true and Azure is configured (after a
 * provider failure, never after a missing key), then the feature's own
 * MIDA_<FEATURE>_FALLBACK provider. `mistral` is the same OpenAI-compatible
 * client on MISTRAL_BASE_URL (https://api.mistral.ai/v1) with MISTRAL_API_KEY;
 * `openai_compatible` is a free host (MIDA_OPENAI_COMPATIBLE_*). Anything else
 * (empty, `azure`, a typo) is Azure — the behaviour before the cards. A missing
 * key is an error on the provider that was chosen; it never moves the call to
 * another one. Azure is a fallback only when a variable names it.
 *
 * $options are AzureOpenAIProvider's named constructor arguments (maxTokens,
 * temperature, responseFormat…) and apply to every leg of the chain.
 */
final class MidaProviderFactory
{
    /** A feature with no settings: always Azure. */
    public const AZURE_ONLY = 'azure_only';

    /** Providers other than Azure, all OpenAI-compatible HTTP hosts. */
    public const OPEN_PROVIDERS = ['fireworks', 'mistral', 'openai_compatible'];

    /** Features whose client is not a chat provider (settings only, Azure in code). */
    public const NON_CHAT_FEATURES = ['embeddings', 'images'];

    /** feature => the config key of its provider switch (null = no switch, Azure). */
    public const FEATURES = [
        'chat' => 'services.mida.provider',
        'email_summary' => 'services.mida.email_summary_provider',
        'ticket_drafts' => 'services.mida.ticket_drafts_provider',
        'fine' => 'services.mida.fine_provider',
        'triage' => 'services.mida.triage_provider',
        'real_estate_text' => 'services.mida.real_estate_text_provider',
        'fine_report' => 'services.mida.fine_report_provider',
        'browser' => 'services.mida.browser_provider',
        'vision_cc' => 'services.mida.vision_cc_provider',
        'vision_accounting' => 'services.mida.vision_accounting_provider',
        'embeddings' => 'services.mida.embeddings_provider',
        'images' => 'services.mida.images_provider',
        self::AZURE_ONLY => null,
    ];

    /**
     * Every AI consumer => its feature. A new class that resolves a provider
     * must be added here (MidaProviderConsumerGuardTest fails otherwise).
     * Moving a consumer is now a setting, not a code change — but client data
     * leaves Azure when it is set, so each switch stays a decision.
     */
    public const CONSUMERS = [
        \App\Services\Mida\MidaChatService::class => 'chat',
        // LF-1737 — the games referee of the Christmas dinner: called with the chat
        // service's own provider, after an event turn, with that turn's reply.
        \App\Support\MidaEventGames::class => 'chat',
        // LF-101089 — a Mida ao telefone com clientes: o mesmo modelo do chat, sem ferramentas.
        \App\Services\Mida\Phone\MidaPhoneClientAssistant::class => 'chat',
        \App\Services\ProcessEmail\EmailAiSummarizer::class => 'email_summary',
        \App\Services\ProcessEmail\ProcessEmailSummarizer::class => 'email_summary',
        \App\Services\Tickets\MidaTicketSuggestionService::class => 'ticket_drafts',
        // LF-100456 — the lost-email triage: subject + sender name/domain and the
        // candidates' holder names.
        \App\Services\ProcessEmail\EmailTriageSuggester::class => 'triage',
        // The CPCV clause carries the deal (prices, conditions, the brief on the
        // parties), the listing text the house.
        \App\Services\RealEstateCpcvClauseWriter::class => 'real_estate_text',
        \App\Services\RealEstateListingTextWriter::class => 'real_estate_text',
        // LF-100612 (André, 04/11) — FINEs may go to Fireworks, after the
        // benchmark on 9 real FINEs; Azure stays as the fallback.
        \App\Services\Fine\FineExtractionService::class => 'fine',
        \App\Services\Fine\FineReportWriter::class => 'fine_report',
        \App\Services\CitizenCard\CitizenCardExtractionService::class => 'vision_cc',
        \App\Services\CitizenCard\CitizenCardReader::class => 'vision_cc',
        // LF-1661 D1 b) (André, 10/11) — images sent in the Mida chat are read by Azure vision.
        \App\Services\Mida\Attachments\AzureMidaImageReader::class => self::AZURE_ONLY,
        // LF-1676 — the Real Vida page text Mida reads to pick the next link.
        \App\Services\Mida\Browser\MidaBrowser::class => 'browser',
        // LF-100716 — o juízo «útil para a L&F?» antes de uma corrida na web
        // inteira: só o pedido da pessoa (nunca texto de páginas).
        \App\Services\Mida\Browser\MidaBrowserJudge::class => 'browser',
        // LF-1656 — faturas, recibos e extratos da empresa (texto/OCR), para o
        // pacote mensal da contabilidade.
        \App\Services\Accounting\AccountingDocumentReader::class => 'vision_accounting',
        \App\Services\Mida\MidaEmbedder::class => 'embeddings',
        \App\Console\Commands\MidaEvalCommand::class => self::AZURE_ONLY,
        // LF-1558 — the Marketing Studio's image model (images/generations and
        // images/edits); the prompt can carry a house's data and its photo.
        \App\Services\MarketingStudio\AzureOpenAIImageGenerator::class => 'images',
        // LF-1919 — gpt-realtime voice sessions: the session carries Mida's prompt for
        // the user and the audio goes browser → Azure directly. Azure only.
        \App\Services\Mida\MidaRealtimeSession::class => self::AZURE_ONLY,
    ];

    /**
     * What a feature is set to: provider (lower-case; empty/unknown = azure at
     * build time), model ('' = the provider's default) and fallback ('none' or
     * a provider name). The fallback default of `fine` is `azure` (config).
     *
     * @return array{provider: string, model: string, fallback: string}
     */
    public static function settings(string $feature): array
    {
        if (! array_key_exists($feature, self::FEATURES)) {
            throw new InvalidArgumentException("Unknown Mida AI feature [{$feature}].");
        }
        $key = self::FEATURES[$feature];
        if ($key === null) {
            return ['provider' => 'azure', 'model' => '', 'fallback' => 'none'];
        }
        $prefix = 'services.mida.'.$feature;

        return [
            'provider' => strtolower(trim((string) config($key, 'azure'))) ?: 'azure',
            'model' => trim((string) config($prefix.'_model', '')),
            'fallback' => strtolower(trim((string) config($prefix.'_fallback', 'none'))) ?: 'none',
        ];
    }

    public static function forFeature(string $feature, array $options = []): MidaConfiguredProvider
    {
        $settings = self::settings($feature);
        if (in_array($feature, self::NON_CHAT_FEATURES, true)) {
            throw new InvalidArgumentException("Mida AI feature [{$feature}] has no chat provider.");
        }

        return $feature === self::AZURE_ONLY
            ? new AzureOpenAIProvider(...$options)
            : self::make($settings['provider'], $options, $settings['model'], $settings['fallback']);
    }

    /**
     * The provider for a declared consumer. A fake the tests bound to
     * MidaProvider (anything that is not a real, configured provider) is kept
     * as is; a real one is replaced by the consumer's feature.
     */
    public static function forConsumer(string $consumer, MidaProvider $injected, array $options = []): MidaProvider
    {
        if (! array_key_exists($consumer, self::CONSUMERS)) {
            throw new InvalidArgumentException("{$consumer} is not a declared Mida AI consumer (MidaProviderFactory::CONSUMERS).");
        }

        return $injected instanceof MidaConfiguredProvider
            ? self::forFeature(self::CONSUMERS[$consumer], $options)
            : $injected;
    }

    /**
     * LF-100612 — the FINE extraction's providers: [the one that reads, the one
     * that reads again when it fails (or null)].
     *
     * MIDA_FINE_PROVIDER=fireworks|mistral|openai_compatible (opt-in; azure is the
     * default) with that host's key set: [that provider on MIDA_FINE_MODEL, the
     * MIDA_FINE_FALLBACK one] — `azure` by default, only when Azure is configured;
     * `none` = no second read. Anything else (`azure`, the default, a typo, no key):
     * Azure reads. Unlike make(), a missing key moves the FINE to Azure: the FINE is
     * a GC waiting on a dialog, not a chat that can say «not configured».
     *
     * LF-101134 (André 23/11) — with Azure reading, MIDA_FINE_FALLBACK may name an
     * open provider (e.g. `mistral`): that one reads again when Azure fails (timeout,
     * 5xx, 429 after its retries), on its default model (MISTRAL_MODEL, …) with the
     * open-provider options (short timeout, one attempt). Only with that provider's
     * key; `azure` (the default), `none`, a typo or no key = [Azure, null], as before.
     *
     * The fallback is not a MidaFallbackProvider leg: a cut answer, an invalid
     * JSON or a timeout are failures only FineExtractionService can see.
     *
     * @return array{0: MidaConfiguredProvider, 1: ?MidaConfiguredProvider}
     */
    public static function forFine(array $azureOptions, array $fireworksOptions): array
    {
        $settings = self::settings('fine');
        $choice = strtolower(trim((string) config(self::FEATURES['fine'], 'fireworks')));
        $fallback = $settings['fallback'];
        if (! in_array($choice, self::OPEN_PROVIDERS, true) || ! self::hasKey($choice)) {
            $second = in_array($fallback, self::OPEN_PROVIDERS, true) && self::hasKey($fallback)
                ? self::leg($fallback, '', $fireworksOptions)
                : null;

            return [self::leg('azure', $choice === 'azure' ? $settings['model'] : '', $azureOptions), $second];
        }

        $second = match (true) {
            $fallback === 'none', $fallback === $choice => null,
            in_array($fallback, self::OPEN_PROVIDERS, true) => self::hasKey($fallback) ? self::leg($fallback, '', $fireworksOptions) : null,
            default => filled(config('services.mida.azure.endpoint')) && filled(config('services.mida.azure.api_key'))
                ? self::leg('azure', '', $azureOptions)
                : null,
        };

        return [self::leg($choice, $settings['model'], $fireworksOptions), $second];
    }

    public static function make(string $provider, array $options = [], string $model = '', string $fallback = 'none'): MidaConfiguredProvider
    {
        $provider = strtolower(trim($provider));
        $fallback = strtolower(trim($fallback));
        $extra = $fallback === '' || $fallback === 'none' || $fallback === $provider
            ? null
            : self::leg($fallback, '', $options);

        if ($provider !== 'fireworks') {
            $primary = self::leg($provider, $model, $options);

            return $extra === null ? $primary : new MidaFallbackProvider([$primary, $extra]);
        }

        $fireworks = (array) config('services.mida.fireworks', []);
        $legs = [$primary = self::leg('fireworks', $model, $options)];

        $fallbackModel = trim((string) ($fireworks['fallback_model'] ?? ''));
        if ($fallbackModel !== '' && $fallbackModel !== $primary->model()) {
            $legs[] = self::leg('fireworks', $fallbackModel, $options);
        }

        if (config('services.mida.fallback_azure') === true
            && filled(config('services.mida.azure.endpoint')) && filled(config('services.mida.azure.api_key'))) {
            $legs[] = new AzureOpenAIProvider(...$options);
        }

        $named = array_map(fn (MidaConfiguredProvider $leg) => $leg->name(), $legs);
        if ($extra !== null && ! ($extra->name() === 'azure' && in_array('azure', $named, true))) {
            $legs[] = $extra;
        }

        return new MidaFallbackProvider($legs);
    }

    /** One provider on one model (empty = its default). Unknown names are Azure. */
    private static function leg(string $provider, string $model, array $options): MidaConfiguredProvider
    {
        $model = trim($model) !== '' ? trim($model) : null;

        return match ($provider) {
            'fireworks' => new FireworksProvider(...['modelOverride' => $model] + $options),
            'mistral' => new OpenAiCompatibleProvider(...[
                'modelOverride' => $model,
                'configKey' => 'services.mida.mistral',
                'providerName' => 'mistral',
                'providerLabel' => 'Mistral',
            ] + $options),
            'openai_compatible' => new OpenAiCompatibleProvider(...['modelOverride' => $model] + $options),
            default => new AzureOpenAIProvider(...['deploymentOverride' => $model] + $options),
        };
    }

    private static function hasKey(string $provider): bool
    {
        return trim((string) config("services.mida.{$provider}.api_key", '')) !== '';
    }
}
