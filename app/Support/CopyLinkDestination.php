<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * LF-100657 (auditoria #59) — para onde pode apontar o /copiar-link.
 *
 * A página mostra o URL debaixo do logótipo da L&F, copia-o e dá um botão
 * «Abrir link». Aceitava qualquer URL http(s): alguém podia mandar a um
 * cliente um link no domínio verdadeiro da L&F que lhe entregava um endereço
 * seu (uma falsa página de consentimento, por exemplo).
 *
 * Todos os chamadores legítimos (os emails ao cliente) passam um URL que o
 * próprio servidor construiu: uma rota da aplicação ou o endereço fixo das
 * avaliações Google. Por isso: o mesmo host da aplicação (o do APP_URL ou o do
 * próprio pedido, com ou sem www) ou um URL exato da lista. Uma lista e não um
 * URL assinado, porque um URL assinado partia os links dos emails já enviados.
 */
final class CopyLinkDestination
{
    public static function isAllowed(mixed $url, Request $request): bool
    {
        if (! is_string($url) || $url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return false;
        }

        if (in_array($url, self::exactUrls(), true)) {
            return true;
        }

        // Um user@ no URL só serve para enganar quem o lê (https://lfimovida.pt@outro.example/).
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = self::normalise($parts['host'] ?? '');
        if ($host === '') {
            return false;
        }

        $ownHosts = array_filter([
            self::normalise((string) parse_url((string) config('app.url'), PHP_URL_HOST)),
            self::normalise($request->getHost()),
        ]);

        return in_array($host, $ownHosts, true);
    }

    /** @return list<string> */
    private static function exactUrls(): array
    {
        return array_values(array_filter([(string) config('app.google_review_url')]));
    }

    private static function normalise(string $host): string
    {
        $host = rtrim(strtolower($host), '.');

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
