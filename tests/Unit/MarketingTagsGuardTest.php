<?php

namespace Tests\Unit;

use App\Support\MarketingTagsGuard;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * LF-1135 — com os valores por omissão do tracking vazios, o risco deixa de ser
 * "uma staging reporta para a conta real" e passa a ser "produção ficou sem
 * tags e ninguém deu por isso". Este guarda faz barulho nesse caso, e só nesse.
 */
class MarketingTagsGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MarketingTagsGuard::resetReported();
    }

    protected function tearDown(): void
    {
        MarketingTagsGuard::resetReported();
        parent::tearDown();
    }

    /** Fora de produção, vazio é precisamente o que se quer. */
    public function test_outside_production_empty_ids_are_the_point(): void
    {
        $this->assertNull(MarketingTagsGuard::warningFor('local', '', '', ''));
        $this->assertNull(MarketingTagsGuard::warningFor('staging', '', '', ''));
        $this->assertNull(MarketingTagsGuard::warningFor('testing', null, null, null));
        // Também só com o rótulo em falta: fora de produção é irrelevante.
        $this->assertNull(MarketingTagsGuard::warningFor('staging', 'AW-123', '456', ''));
    }

    /** Produção configurada nas três peças: calado. */
    public function test_production_with_all_three_set_is_silent(): void
    {
        $this->assertNull(MarketingTagsGuard::warningFor('production', 'AW-123', '456', 'rotulo'));
    }

    /**
     * C1-11 — o caso silencioso: gtag e pixel carregam, mas sem rótulo o
     * googleAdsSendTo() devolve null e nenhuma conversão é reportada.
     */
    public function test_production_with_the_id_but_no_conversion_label_warns(): void
    {
        $warning = MarketingTagsGuard::warningFor('production', 'AW-123', '456', '');

        $this->assertNotNull($warning);
        $this->assertStringContainsString('GOOGLE_ADS_CONVERSION_LABEL', $warning);
        // Nomeia a variável, nunca um valor.
        $this->assertStringNotContainsString('AW-123', $warning);
        $this->assertStringNotContainsString('456', $warning);
    }

    /** E ao contrário: um rótulo sem ID também não mede nada. */
    public function test_production_with_the_label_but_no_ads_id_warns(): void
    {
        $warning = MarketingTagsGuard::warningFor('production', '', '456', 'rotulo');

        $this->assertNotNull($warning);
        $this->assertStringContainsString('GOOGLE_ADS_ID', $warning);
        $this->assertStringNotContainsString('rotulo', $warning);
    }

    public function test_production_without_the_google_ads_id_warns(): void
    {
        $warning = MarketingTagsGuard::warningFor('production', '', '456', 'rotulo');

        $this->assertNotNull($warning);
        $this->assertStringContainsString('GOOGLE_ADS_ID', $warning);
        $this->assertStringNotContainsString('META_PIXEL_ID', $warning);
    }

    public function test_production_without_the_meta_pixel_warns_too(): void
    {
        $warning = MarketingTagsGuard::warningFor('production', 'AW-123', '   ', 'rotulo');

        $this->assertNotNull($warning);
        $this->assertStringContainsString('META_PIXEL_ID', $warning);
    }

    /**
     * O nível é o ponto todo: `error` é o que este deployment reencaminha para
     * o Sentry (LOG_LEVEL_SENTRY=error). Um `warning` seria uma linha que
     * ninguém lê.
     */
    public function test_the_check_logs_at_error_level_once(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['tracking.google_ads_id' => '', 'tracking.meta_pixel_id' => '']);

        Log::spy();

        MarketingTagsGuard::check();
        MarketingTagsGuard::check();

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(fn ($message, $context = []) => str_contains($message, 'GOOGLE_ADS_ID')
                && ($context['task'] ?? null) === 'LF-1135');
    }

    public function test_the_check_stays_quiet_when_production_is_configured(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config([
            'tracking.google_ads_id' => 'AW-123',
            'tracking.meta_pixel_id' => '456',
            'tracking.google_ads_conversion_label' => 'rotulo',
        ]);

        Log::spy();

        MarketingTagsGuard::check();

        Log::shouldNotHaveReceived('error');
    }
}
