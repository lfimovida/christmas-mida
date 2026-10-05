<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title inertia>{{ config('app.name', 'Laravel') }}</title>
        <base href="{{ config('app.base_path', '/') }}">
        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />
        <link rel="icon" type="image/x-icon" href="logo.ico">
        <link href="https://fonts.cdnfonts.com/css/bw-modelica-ss02" rel="stylesheet">

        <!-- Scripts -->
        @routes
        @viteReactRefresh
        @vite(['resources/js/app.jsx', "resources/js/Pages/{$page['component']}.jsx"])
        @inertiaHead

        {{--
            Marketing tags (Google Ads gtag.js + Meta Pixel) are NOT loaded here.
            Both set cookies, so under the Política de Cookies they may only run
            after the visitor accepts the "marketing" category. We publish the
            IDs and resources/js/lib/tracking.js injects the tags once consent
            exists. The Meta <noscript> pixel is gone for the same reason: it
            fires unconditionally and cannot be gated.

            LF-1135: the IDs go to guests only. With enhanced conversions on,
            gtag ships typed form fields (emails) to Google, and in a signed-in
            session those are clients' emails typed by staff.
        --}}
        @php
            $lfTracking = auth()->guest() ? [
                'googleAdsId' => config('tracking.google_ads_id'),
                'googleAdsConversionLabel' => config('tracking.google_ads_conversion_label'),
                'metaPixelId' => config('tracking.meta_pixel_id'),
            ] : (object) [];
        @endphp
        <script>
            window.__lfTracking = @json($lfTracking);
        </script>
    </head>

    <body class="font-sans antialiased">
        @inertia
        <div id="root"></div>
    </body>

</html>
