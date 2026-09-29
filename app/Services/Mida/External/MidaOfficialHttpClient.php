<?php

namespace App\Services\Mida\External;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class MidaOfficialHttpClient
{
    /**
     * How the Mida identifies itself to the official sites it fetches from.
     *
     * The +URL is the address a site operator uses to reach whoever is fetching their
     * pages, so it must be a domain L&F actually owns. Shared with MidaDreFeedClient so
     * the two cannot drift into identifying themselves differently — or, as the DRE
     * client did, not at all.
     */
    public const USER_AGENT = 'LF-Mida/1.0 (+https://lfimovida.pt)';

    /** @param list<string> $allowedHosts */
    public function getHtml(string $url, array $allowedHosts): string
    {
        $maxBytes = (int) config('services.mida.external.max_listing_bytes', 4 * 1024 * 1024);
        $response = $this->requestFollowingSafeRedirects($url, $allowedHosts, 'text/html', null, $maxBytes);
        if (strlen($response->body()) > $maxBytes) {
            throw new RuntimeException('A página oficial excede o tamanho máximo permitido.');
        }

        return $response->body();
    }

    /** @param list<string> $allowedHosts */
    public function downloadPdf(string $url, array $allowedHosts, string $prefix): string
    {
        $maxBytes = (int) config('services.mida.external.max_pdf_bytes', 20 * 1024 * 1024);
        $path = tempnam(sys_get_temp_dir(), 'mida-'.$prefix.'-');
        if ($path === false) {
            throw new RuntimeException('Não foi possível criar o ficheiro temporário do documento oficial.');
        }

        try {
            $this->requestFollowingSafeRedirects($url, $allowedHosts, 'application/pdf', $path, $maxBytes);
            clearstatcache(true, $path);
            if ((filesize($path) ?: 0) > $maxBytes) {
                throw new RuntimeException('O documento oficial excede o tamanho máximo permitido.');
            }
            $handle = fopen($path, 'rb');
            $signature = is_resource($handle) ? fread($handle, 5) : false;
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($signature !== '%PDF-') {
                throw new RuntimeException('A resposta oficial não tem uma assinatura PDF válida.');
            }

            return $path;
        } catch (Throwable $exception) {
            @unlink($path);
            throw $exception;
        }
    }

    /** @param list<string> $allowedHosts */
    public function normalizeUrl(string $url, string $baseUrl, array $allowedHosts): ?string
    {
        $url = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($url === '' || str_starts_with($url, '#') || str_starts_with(strtolower($url), 'javascript:')) {
            return null;
        }

        if (str_starts_with($url, '//')) {
            $url = 'https:'.$url;
        } elseif (str_starts_with($url, '/')) {
            $url = 'https://'.parse_url($baseUrl, PHP_URL_HOST).$url;
        } elseif (! preg_match('~^https?://~i', $url)) {
            $basePath = dirname((string) parse_url($baseUrl, PHP_URL_PATH));
            $url = 'https://'.parse_url($baseUrl, PHP_URL_HOST).rtrim(str_replace('\\', '/', $basePath), '/').'/'.$url;
        }

        try {
            $this->assertAllowed($url, $allowedHosts);
        } catch (RuntimeException) {
            return null;
        }

        $parts = parse_url($url);

        return 'https://'.strtolower((string) $parts['host']).($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /** @param list<string> $allowedHosts */
    private function requestFollowingSafeRedirects(
        string $url,
        array $allowedHosts,
        string $accept,
        ?string $sink = null,
        ?int $maxBytes = null,
    ): Response {
        for ($redirects = 0; $redirects <= 5; $redirects++) {
            $this->assertAllowed($url, $allowedHosts);
            if ($sink !== null) {
                file_put_contents($sink, '');
            }
            $options = ['allow_redirects' => false];
            if ($sink !== null) {
                $options['sink'] = $sink;
            }
            if ($maxBytes !== null) {
                $options['on_headers'] = function ($response) use ($maxBytes, $accept): void {
                    $declared = (int) ($response->getHeaderLine('Content-Length') ?: 0);
                    if ($declared > $maxBytes) {
                        throw new RuntimeException(str_contains($accept, 'pdf')
                            ? 'O documento oficial excede o tamanho máximo permitido.'
                            : 'A página oficial excede o tamanho máximo permitido.');
                    }
                };
                $options['progress'] = function ($downloadTotal, $downloadedBytes) use ($maxBytes, $accept): void {
                    if (($downloadTotal > 0 && $downloadTotal > $maxBytes) || $downloadedBytes > $maxBytes) {
                        throw new RuntimeException(str_contains($accept, 'pdf')
                            ? 'O documento oficial excede o tamanho máximo permitido.'
                            : 'A página oficial excede o tamanho máximo permitido.');
                    }
                };
            }
            // www.impic.pt intermittently answers 5xx for a listing it serves fine
            // moments later, so a transient server error is retried a couple of
            // times. Nothing else is: a 4xx or a challenge is an answer, not a blip.
            $response = Http::withOptions($options)
                ->withHeaders([
                    'Accept' => $accept.',text/html;q=0.8,*/*;q=0.5',
                    'User-Agent' => self::USER_AGENT,
                ])
                ->connectTimeout((int) config('services.mida.external.connect_timeout_seconds', 10))
                ->timeout((int) config('services.mida.external.timeout_seconds', 30))
                ->retry(3, 500, fn (?Throwable $exception) => $exception instanceof RequestException
                    ? $exception->response->serverError()
                    : $exception instanceof ConnectionException, throw: false)
                ->get($url);

            if ($response->redirect()) {
                if ($redirects === 5) {
                    throw new RuntimeException('Demasiados redirecionamentos na fonte oficial.');
                }
                $next = $this->normalizeUrl((string) $response->header('Location'), $url, $allowedHosts);
                if ($next === null) {
                    throw new RuntimeException('Redirecionamento para um destino não autorizado.');
                }
                $url = $next;

                continue;
            }

            $challengeBody = $sink !== null && is_file($sink) ? file_get_contents($sink, false, null, 0, 8192) : null;
            $challenge = $this->detectBotChallenge($response, is_string($challengeBody) ? $challengeBody : null);
            if ($challenge !== null) {
                throw MidaOfficialSourceBlocked::for(
                    (string) parse_url($url, PHP_URL_HOST),
                    $url,
                    $challenge
                );
            }

            if (! $response->successful()) {
                throw new RuntimeException('Falha ao consultar a fonte oficial (HTTP '.$response->status().').');
            }

            return $response;
        }

        throw new RuntimeException('Não foi possível consultar a fonte oficial.');
    }

    /**
     * Name the anti-bot interstitial an official site answered with, or null when
     * the response is the document/page itself. Both shields seen in production
     * lie about the status code — the F5/Shape one answers 200 with a JavaScript
     * challenge, Cloudflare answers 403 — so we match on the response, not on it.
     */
    private function detectBotChallenge(Response $response, ?string $body = null): ?string
    {
        if (str_contains(strtolower((string) $response->header('Cf-Mitigated')), 'challenge')) {
            return 'Cloudflare managed challenge';
        }

        $type = strtolower((string) $response->header('Content-Type'));
        if ($type !== '' && ! str_contains($type, 'html') && ! str_contains($type, 'xml')) {
            return null;
        }

        $head = substr($body ?? $response->body(), 0, 8192);
        if (str_contains($head, 'window["bobcmn"]') || str_contains($head, '/TSPD/')) {
            return 'F5/Shape bot defense';
        }
        if (str_contains($head, 'cf_chl_opt') || str_contains($head, 'A rever a segurança da sua ligação')) {
            return 'Cloudflare managed challenge';
        }

        return null;
    }

    /** @param list<string> $allowedHosts */
    private function assertAllowed(string $url, array $allowedHosts): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $allowed = array_map('strtolower', $allowedHosts);
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ! in_array($host, $allowed, true)
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            throw new RuntimeException('URL da fonte oficial não autorizada.');
        }
    }
}
