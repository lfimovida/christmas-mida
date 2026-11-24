<?php

namespace App\Services\Mida;

/**
 * LF-100940 — search_user_manual hands the model RELATIVE article links
 * (/manual/<slug>, route('manual.show', …, false)). The model sometimes adds a
 * host of its own: DEV round 8 (16/11) printed «[Processos de Crédito]
 * (https://lfseguros.pt/manual/processos-de-credito)» on 7 answers, a domain that
 * is not the platform, and the chat opens external links in a new tab.
 *
 * Manual articles live only on the platform, so an absolute /manual/… link on
 * any other host is rewritten to the relative path. Every other absolute URL
 * (DRE, Banco de Portugal, ASF… which the tools return as official URLs) stays.
 */
final class MidaPlatformLinks
{
    public static function relativize(string $content, ?string $appUrl = null): string
    {
        $appHost = strtolower((string) parse_url($appUrl ?? (string) config('app.url'), PHP_URL_HOST));

        return (string) preg_replace_callback(
            '~\bhttps?://([a-z0-9.-]+)(?::\d+)?(/manual(?![\w-])(?:/[^\s)\]>"\']*)?)~i',
            fn (array $m) => strtolower($m[1]) === $appHost && $appHost !== '' ? $m[0] : $m[2],
            $content
        );
    }
}
