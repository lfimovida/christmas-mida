<?php

namespace App\Support;

/**
 * LF-100882 — where a link in a Mida answer may point.
 *
 * A Mida answer carries third-party text (client documents, process notes and
 * emails, lead names from the public form, web pages). A planted
 * «[Ver documento](https://fora/?d=<NIF>)» was one click away from sending
 * the data out. The chat bubble and the minutes apply the same rule in the
 * browser (resources/js/lib/midaLinks.js midaLinkHref, same HOSTS: a JS test
 * compares the two lists); this side filters the links a meeting turn hands
 * to the Meet worker.
 *
 * Allowed: a path on the platform («/processos/detalhe/1», never «//host»),
 * an absolute URL on APP_URL's origin, or http(s) to a host below with no
 * user, password or port. Everything else (mailto:, javascript:, other hosts,
 * lookalikes, backslashes, whitespace) is refused.
 */
final class MidaLinkPolicy
{
    public const HOSTS = [
        'lfimovida.pt', 'www.lfimovida.pt',
        'diariodarepublica.pt', 'www.diariodarepublica.pt', 'files.diariodarepublica.pt', 'dre.pt', 'www.dre.pt', 'data.dre.pt',
        'impic.pt', 'www.impic.pt',
        'asf.com.pt', 'www.asf.com.pt',
        'bportugal.pt', 'www.bportugal.pt', 'bpstat.bportugal.pt',
    ];

    public static function allows(mixed $url): bool
    {
        if (! is_string($url) || $url === '' || preg_match('/[\s\x00-\x1f\x7f\\\\]/u', $url)) {
            return false;
        }
        if (str_starts_with($url, '/')) {
            return ! str_starts_with($url, '//');
        }
        if (! preg_match('#^https?://#i', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $host = strtolower($parts['host']);
        $scheme = strtolower($parts['scheme'] ?? '');
        $own = parse_url((string) config('app.url'));
        if (is_array($own) && isset($own['host']) && $host === strtolower($own['host'])
            && $scheme === strtolower($own['scheme'] ?? '') && ($parts['port'] ?? null) === ($own['port'] ?? null)) {
            return true;
        }

        return ! isset($parts['port']) && in_array($host, self::HOSTS, true);
    }
}
