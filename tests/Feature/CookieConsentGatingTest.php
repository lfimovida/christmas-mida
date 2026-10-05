<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * LF-254 — the marketing tags must not load before consent.
 *
 * The banner itself is React and this repo has no JS test runner, so what is
 * guarded here is the part that made the site non-compliant in the first place:
 * Google Ads and the Meta Pixel hardcoded into the root template, running on
 * every page view before anyone was asked anything. If they ever come back to
 * app.blade.php, no amount of banner UI helps.
 */
class CookieConsentGatingTest extends TestCase
{
    private function rootTemplate(): string
    {
        return file_get_contents(resource_path('views/app.blade.php'));
    }

    private function trackingConfig(): string
    {
        return file_get_contents(config_path('tracking.php'));
    }

    public function test_the_root_template_does_not_load_the_marketing_tags_itself(): void
    {
        $blade = $this->rootTemplate();

        $this->assertStringNotContainsString('googletagmanager.com', $blade);
        $this->assertStringNotContainsString('connect.facebook.net', $blade);

        // The <noscript> pixel is ungateable — it fires on parse, before any JS
        // could check consent — so it must be gone, not merely moved.
        $this->assertStringNotContainsString('facebook.com/tr', $blade);
    }

    public function test_the_root_template_publishes_the_tag_ids_for_the_consent_gate(): void
    {
        $blade = $this->rootTemplate();

        $this->assertStringContainsString('window.__lfTracking', $blade);
        $this->assertStringContainsString("config('tracking.google_ads_id')", $blade);
        $this->assertStringContainsString("config('tracking.meta_pixel_id')", $blade);
    }

    public function test_tag_ids_default_to_empty_so_a_missing_variable_never_means_production(): void
    {
        // LF-1135 — these defaults WERE the production IDs, "so no environment
        // needs changing". A default applies exactly where the variable is
        // absent, which is a fresh staging or a local copy — the environments
        // that must never touch the real Ads account. On lf-mida, which sets
        // none of the three, the defaults won and a staging page view reached
        // production tags.
        $config = $this->trackingConfig();

        $this->assertStringContainsString("env('GOOGLE_ADS_ID', '')", $config);
        $this->assertStringContainsString("env('META_PIXEL_ID', '')", $config);
        $this->assertStringContainsString("env('GOOGLE_ADS_CONVERSION_LABEL', '')", $config);
    }

    public function test_both_trackers_are_injected_only_behind_the_marketing_gate(): void
    {
        $tracking = file_get_contents(resource_path('js/lib/tracking.js'));

        // Exactly one call site each, and both inside the consent check.
        $this->assertSame(1, substr_count($tracking, 'loadGoogleAds(googleAdsId)'));
        $this->assertSame(1, substr_count($tracking, 'loadMetaPixel(metaPixelId)'));

        $gate = strpos($tracking, "if (hasConsent('marketing'))");
        $this->assertNotFalse($gate, 'The loader must gate on the marketing category.');
        $this->assertGreaterThan($gate, strpos($tracking, 'loadGoogleAds(googleAdsId)'));
        $this->assertGreaterThan($gate, strpos($tracking, 'loadMetaPixel(metaPixelId)'));
    }

    /**
     * Withdrawal has to clear the cookies on the domain the trackers actually
     * wrote them on — the registrable domain, not the host we are served from.
     * On lf.outsmartis.dev the cookie lives on .outsmartis.dev, so a cleaner
     * that only tries the host leaves every identifier behind while reporting
     * the consent as withdrawn.
     */
    public function test_withdrawal_clears_cookies_up_the_domain_chain(): void
    {
        $tracking = file_get_contents(resource_path('js/lib/tracking.js'));

        $this->assertStringContainsString('function cookieDomainCandidates(', $tracking);
        $this->assertStringContainsString(
            'cookieDomainCandidates(window.location.hostname)',
            $tracking,
            'clearTrackerCookies() must build its Domain list from the walker.',
        );

        // The old, broken shape: only the host, bare and dotted.
        $this->assertStringNotContainsString('[null, host, `.${host}`]', $tracking);
    }

    public function test_accept_and_reject_carry_identical_visual_weight(): void
    {
        $banner = file_get_contents(
            resource_path('js/Components/CookieConsent/CookieConsentBanner.jsx'),
        );

        // Both decisions must render with the same class constant. A filled
        // "accept" beside a ghost "reject" makes refusing the harder path,
        // which is the dark pattern that invalidates the consent.
        $this->assertSame(
            2,
            substr_count($banner, 'className={DECISION_BUTTON}'),
            'Accept and reject must share DECISION_BUTTON — restyle both or neither.',
        );

        // No per-button ordering trick reinstating a visual hierarchy.
        $this->assertStringNotContainsString('sm:order-3', $banner);
    }

    public function test_no_conversion_label_is_hardcoded_in_the_front_end(): void
    {
        // An environment that blanks GOOGLE_ADS_ID must not still carry the
        // production conversion action around in the bundle.
        foreach (['js/Pages/Financiamento.jsx', 'js/Pages/Simulate/Index.jsx'] as $source) {
            $this->assertStringNotContainsString(
                'AW-',
                file_get_contents(resource_path($source)),
                "{$source} must take the conversion target from config, not a literal.",
            );
        }

        // And the config file carries no production identifier either: the
        // conversion label is as much a production credential as the container
        // ID (LF-1135).
        $config = $this->trackingConfig();

        foreach (['AW-', 'WvvWCIiG', '2216717332158595'] as $literal) {
            $this->assertStringNotContainsString(
                $literal,
                $config,
                'config/tracking.php must not carry production tag identifiers.',
            );
        }
    }

    public function test_the_consent_store_denies_every_optional_category_until_asked(): void
    {
        $store = file_get_contents(resource_path('js/lib/cookieConsent.js'));

        // hasConsent() must answer false when nothing has been decided — prior
        // consent is the whole point.
        $this->assertStringContainsString(
            'return consent ? consent[category] === true : false;',
            $store,
        );
    }
}
