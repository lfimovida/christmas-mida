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
    | The defaults are the IDs that were previously inlined, so no environment
    | change is needed to keep the existing tags working. Set either to an empty
    | string to disable that tag entirely (e.g. on dev/staging).
    |
    */

    'google_ads_id' => env('GOOGLE_ADS_ID', 'AW-17872324702'),

    'meta_pixel_id' => env('META_PIXEL_ID', '2216717332158595'),

    /*
    | The conversion action reported when a lead form or public simulator is
    | submitted. Kept alongside the container ID so an environment that blanks
    | GOOGLE_ADS_ID is not still carrying a production conversion label around;
    | blanking either one disables conversion reporting entirely.
    */
    'google_ads_conversion_label' => env('GOOGLE_ADS_CONVERSION_LABEL', 'WvvWCIiG_-gbEN6QmMpC'),

];
