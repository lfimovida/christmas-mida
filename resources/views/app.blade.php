<!DOCTYPE html>
{{-- LF-100369 G3 — o site é só pt-PT (o locale da app é «pt», que o
     leitor de ecrã e o motor de busca leem como português genérico). --}}
{{-- LF-1681 — com PLATFORM_V2_TYPE_ENABLED a letra passa a Geist (app.css);
     no servidor, para não piscar a BwModelica antes do React. --}}
<html lang="pt-PT"@if (\App\Support\Features::platformV2Type()) data-type="v2"@endif>

    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        {{-- LF-100369 G3 — título, descrição e Open Graph no HTML do servidor
             (App\Support\PageMeta). Os crawlers de pré-visualização (WhatsApp,
             Facebook, LinkedIn) não correm JS; o atributo `inertia` deixa o
             <Head> do cliente substituí-los nas navegações seguintes. --}}
        {{-- Bloco @php e não @php(...): a forma em linha seguida de um bloco
             @php … @endphp mais abaixo engole o HTML entre os dois. --}}
        @php
            $meta = \App\Support\PageMeta::for(request(), $page ?? []);
        @endphp
        <title inertia>{{ $meta['title'] }}</title>
        @if ($meta['description'])
            <meta inertia name="description" content="{{ $meta['description'] }}">
            <meta inertia property="og:description" content="{{ $meta['description'] }}">
            <meta inertia name="twitter:description" content="{{ $meta['description'] }}">
        @endif
        @if ($meta['robots'])
            <meta inertia name="robots" content="{{ $meta['robots'] }}">
        @endif
        @if ($meta['canonical'])
            <link inertia rel="canonical" href="{{ $meta['canonical'] }}">
            <meta inertia property="og:url" content="{{ $meta['canonical'] }}">
        @endif
        <meta inertia property="og:type" content="website">
        <meta inertia property="og:site_name" content="Grupo L&amp;F">
        <meta inertia property="og:locale" content="pt_PT">
        <meta inertia property="og:title" content="{{ $meta['title'] }}">
        <meta inertia property="og:image" content="{{ $meta['image'] }}">
        <meta inertia property="og:image:width" content="1200">
        <meta inertia property="og:image:height" content="630">
        <meta inertia name="twitter:card" content="summary_large_image">
        <meta inertia name="twitter:title" content="{{ $meta['title'] }}">
        <meta inertia name="twitter:image" content="{{ $meta['image'] }}">
        <base href="{{ config('app.base_path', '/') }}">
        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />
        <link rel="icon" type="image/x-icon" href="logo.ico">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">
        {{-- LF-100369 G10 — saiu o <link> para fonts.cdnfonts.com: dava 403 em
             todas as páginas e a BwModelica já é servida pelo app.css. --}}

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

            LF-100874: and never on the client's token pages (/publico/docs,
            /publico/escolha, …): gtag and the pixel send the page URL, and the
            token in it is the page's only credential. See MarketingTagsScope.
        --}}
        @php
            $lfTagsAllowed = \App\Support\MarketingTagsScope::allowsTagsOn(request());
            $lfTracking = auth()->guest() && $lfTagsAllowed ? [
                'googleAdsId' => config('tracking.google_ads_id'),
                'googleAdsConversionLabel' => config('tracking.google_ads_conversion_label'),
                'metaPixelId' => config('tracking.meta_pixel_id'),
            ] : (object) [];
        @endphp
        @unless ($lfTagsAllowed)
            {{-- LF-100874: the next page must not get this URL (token) as its referrer. --}}
            <meta name="referrer" content="no-referrer">
        @endunless
        <script>
            window.__lfTracking = @json($lfTracking);
        </script>
    </head>

    <body class="font-sans antialiased">
        @inertia
        <div id="root"></div>
    </body>

</html>
