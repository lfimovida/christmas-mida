<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third-party marketing tags
    |--------------------------------------------------------------------------
    |
    | These IDs used to be hardcoded in resources/views/app.blade.php, where the
    | tags loaded on every page view before the visitor had consented to
    | anything. They are now handed to the front-end (see the CookieConsent
    | component) which only injects them once the "marketing" category has been
    | accepted, as the published Política de Cookies promises.
    |
    | LF-1135 — the defaults are EMPTY, and must stay empty.
    |
    | They used to be the production IDs, "so no environment needs changing for
    | the existing tags to keep working". But a written default applies exactly
    | where the variable is ABSENT — a fresh staging, a throwaway environment,
    | someone's local copy — which is precisely where production tags must not
    | be. It is worse than having no default at all: nothing fails, nothing is
    | logged, and the environment silently reports to the real Google Ads
    | account. That is what happened on lf-mida, which sets none of the three:
    | the browser fetched gtag.js for the production container and Meta's
    | config for the real pixel from a staging page view.
    |
    | With empty defaults, a missing variable can only mean "no tags here", and
    | non-production environments are safe by construction instead of by
    | remembering to set three variables. PRODUCTION therefore has to SET these
    | three explicitly — see the PR body.
    |
    */

    'google_ads_id' => env('GOOGLE_ADS_ID', ''),

    'meta_pixel_id' => env('META_PIXEL_ID', ''),

    /*
    | The conversion action reported when a lead form or public simulator is
    | submitted. Kept alongside the container ID so an environment that blanks
    | GOOGLE_ADS_ID is not still carrying a production conversion label around;
    | blanking either one disables conversion reporting entirely.
    */
    'google_ads_conversion_label' => env('GOOGLE_ADS_CONVERSION_LABEL', ''),

];
