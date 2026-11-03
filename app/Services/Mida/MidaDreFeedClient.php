<?php

namespace App\Services\Mida;

use App\Services\Mida\External\MidaOfficialHttpClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MidaDreFeedClient
{
    private const FILES_HOST = 'files.diariodarepublica.pt';

    private const ELI_HOST = 'data.dre.pt';

    private const PORTAL_HOST = 'diariodarepublica.pt';

    public function __construct(private readonly MidaDreRelevancePolicy $relevance) {}

    /** @return list<array<string, mixed>> */
    public function fetch(int $limit): array
    {
        $limit = min(max($limit, 1), 50);
        $items = [];
        $seen = [];

        // LF-100426: the feed only carries the day's acts, so a series that is
        // down today cannot be recovered tomorrow, and one failing feed must not
        // throw away what the other one answered. A feed that fails is logged
        // as an error (GlitchTip) and the rest is ingested; only when EVERY feed
        // fails is there nothing to ingest and the failure is rethrown.
        $feeds = (array) config('services.mida.dre.feeds', []);
        $failures = [];
        $lastFailure = null;
        foreach ($feeds as $feed) {
            try {
                $response = $this->requestFollowingSafeRedirects((string) ($feed['url'] ?? ''));
                $parsed = $this->parse($response->body(), 500, $feed);
            } catch (\Throwable $exception) {
                $lastFailure = $exception;
                $failures[] = (string) ($feed['key'] ?? ($feed['series'] ?? '?'));
                Log::error('Falha ao consultar um feed do DRE; a outra série segue.', [
                    'feed' => end($failures),
                    'error' => $exception->getMessage(),
                ]);

                continue;
            }
            foreach ($parsed as $item) {
                if (isset($seen[$item['source_key']])) {
                    continue;
                }
                $seen[$item['source_key']] = true;
                $items[] = $item;
            }
        }
        if ($failures !== [] && count($failures) === count($feeds) && $lastFailure !== null) {
            throw $lastFailure;
        }

        usort($items, fn (array $left, array $right) => [
            $right['published_at'], $right['series'] === 'II' ? 1 : 0, $right['title'],
        ] <=> [
            $left['published_at'], $left['series'] === 'II' ? 1 : 0, $left['title'],
        ]);

        // LF-100426: the cap is applied after the relevance filter, so what it
        // drops is relevant by definition and, the feed having only the day,
        // lost for good. Never silently.
        if (count($items) > $limit) {
            Log::warning('O feed do DRE tem mais atos relevantes do que o limite; os restantes não foram ingeridos.', [
                'relevant' => count($items),
                'limit' => $limit,
                'dropped' => count($items) - $limit,
            ]);
        }

        return array_slice($items, 0, $limit);
    }

    /** @return list<array<string, mixed>> */
    public function fetchManifest(string $name, int $limit): array
    {
        $manifest = config('mida_dre_history.manifests.'.$name);
        if (! is_array($manifest)) {
            throw new RuntimeException("Manifest histórico DRE não encontrado: {$name}.");
        }

        return $this->parseManifest($manifest, $limit);
    }

    /**
     * Validate a deliberately curated list through the same item builder and
     * relevance policy used by the live feeds. This method never discovers or
     * downloads documents.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    public function parseManifest(array $entries, int $limit = 50): array
    {
        $limit = min(max($limit, 1), 500);
        $items = [];
        $seen = [];

        foreach ($entries as $entry) {
            $series = (string) ($entry['series'] ?? '');
            $part = isset($entry['part']) ? (string) $entry['part'] : null;
            if (! in_array($series, ['I', 'II'], true) || ($series === 'II' && $part !== 'E')) {
                throw new RuntimeException('A série/parte de um item do manifest DRE não é suportada.');
            }

            $item = $this->buildItem(
                (string) ($entry['title'] ?? ''),
                (string) ($entry['description'] ?? ''),
                (string) ($entry['official_url'] ?? ''),
                $series,
                $part,
                isset($entry['origin_institution']) ? (string) $entry['origin_institution'] : null,
            );
            if ($item === null || isset($seen[$item['source_key']])) {
                continue;
            }

            $seen[$item['source_key']] = true;
            $items[] = $item;
            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    /**
     * Parse one official feed and retain only documents accepted by the LF policy.
     *
     * @param  array{series?: string, part?: ?string, key?: string}  $feedMetadata
     * @return list<array<string, mixed>>
     */
    public function parse(string $xml, int $limit = 50, array $feedMetadata = ['series' => 'I', 'part' => null]): array
    {
        $limit = min(max($limit, 1), 500);
        $series = (string) ($feedMetadata['series'] ?? 'I');
        $part = isset($feedMetadata['part']) ? (string) $feedMetadata['part'] : null;
        if (! in_array($series, ['I', 'II'], true) || ($series === 'II' && $part !== 'E')) {
            throw new RuntimeException('A série/parte configurada para o feed DRE não é suportada.');
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $feed = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            if ($feed === false || ! isset($feed->channel->item)) {
                throw new RuntimeException('O feed RSS do DRE é inválido ou não contém itens.');
            }

            $items = [];
            $seen = [];
            foreach ($feed->channel->item as $node) {
                $item = $this->buildItem(
                    trim((string) $node->title),
                    trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $node->description))),
                    trim((string) $node->link),
                    $series,
                    $part,
                );
                if ($item === null || isset($seen[$item['source_key']])) {
                    continue;
                }

                $seen[$item['source_key']] = true;
                $items[] = $item;
                if (count($items) >= $limit) {
                    break;
                }
            }

            return $items;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function downloadPdf(string $url): string
    {
        $url = $this->normalizePdfUrl($url)
            ?? throw new RuntimeException('URL de PDF DRE não autorizada.');
        $path = tempnam(sys_get_temp_dir(), 'mida-dre-');
        if ($path === false) {
            throw new RuntimeException('Não foi possível criar o ficheiro temporário do PDF DRE.');
        }

        try {
            $maxBytes = (int) config('services.mida.dre.max_pdf_bytes', 15 * 1024 * 1024);
            $this->requestFollowingSafeRedirects($url, $path, $maxBytes);
            clearstatcache(true, $path);
            if ((filesize($path) ?: 0) > $maxBytes) {
                throw new RuntimeException('O PDF DRE excede o tamanho máximo permitido.');
            }
            $handle = fopen($path, 'rb');
            $signature = is_resource($handle) ? fread($handle, 5) : false;
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($signature !== '%PDF-') {
                throw new RuntimeException('A resposta do DRE não tem uma assinatura PDF válida.');
            }

            return $path;
        } catch (\Throwable $exception) {
            @unlink($path);
            throw $exception;
        }
    }

    public function normalizePdfUrl(string $url, ?string $expectedSeries = null): ?string
    {
        $parts = parse_url($url);
        $path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $pathSeries = null;
        if ($host === self::FILES_HOST && preg_match('~^/(1|2)s/.+\.pdf$~i', $path, $match)) {
            $pathSeries = $match[1] === '1' ? 'I' : 'II';
        } elseif ($host === self::ELI_HOST && $this->isSeriesOneEliPdfPath($path)) {
            $pathSeries = 'I';
        }

        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ! in_array($host, [self::FILES_HOST, self::ELI_HOST], true)
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || isset($parts['query']) || isset($parts['fragment'])
            || $pathSeries === null
            || ($expectedSeries !== null && $pathSeries !== $expectedSeries)) {
            return null;
        }

        return 'https://'.$host.$path;
    }

    private function stableSourceKey(string $series, string $identifier, string $publishedAt): string
    {
        return hash('sha256', implode('|', ['DRE', $series, $identifier, $publishedAt]));
    }

    private function documentType(string $title): ?string
    {
        foreach ([
            'Resolução do Conselho de Ministros', 'Declaração de Retificação',
            'Norma Regulamentar', 'Decreto Regulamentar', 'Decreto-Lei',
            'Lei Orgânica', 'Portaria', 'Lei', 'Aviso',
        ] as $type) {
            if (preg_match('/^'.preg_quote($type, '/').'\b/iu', $title)) {
                return $type;
            }
        }

        return null;
    }

    private function officialIdentifier(string $title): ?string
    {
        if (preg_match('/^(.+?\bn\.?º\s*[0-9A-ZÀ-ÖØ-öø-ÿ.\/-]+)/iu', $title, $match)) {
            return trim($match[1]);
        }

        return null;
    }

    private function originInstitution(string $description, string $series, ?string $explicit = null): ?string
    {
        $institutions = $series === 'II'
            ? array_keys((array) config('services.mida.dre.relevance.series_ii_e.institutions', []))
            : (array) config('services.mida.dre.relevance.series_i.origin_institutions', []);
        usort($institutions, fn ($left, $right) => mb_strlen((string) $right) <=> mb_strlen((string) $left));

        if ($explicit !== null && ! in_array($explicit, $institutions, true)) {
            return null;
        }

        foreach ($institutions as $institution) {
            if ($explicit !== null && $explicit !== $institution) {
                continue;
            }
            if (str_starts_with(mb_strtolower($description), mb_strtolower((string) $institution))) {
                return (string) $institution;
            }
        }

        return null;
    }

    private function dateFromTitle(string $title, string $series): ?string
    {
        if (! preg_match('/\bSérie '.preg_quote($series, '/').' de (\d{4}-\d{2}-\d{2})\b/u', $title, $match)) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $match[1]);
        } catch (\Throwable) {
            return null;
        }

        return $date && $date->format('Y-m-d') === $match[1] ? $match[1] : null;
    }

    private function requestFollowingSafeRedirects(string $url, ?string $sink = null, ?int $maxBytes = null): Response
    {
        for ($redirects = 0; $redirects <= 5; $redirects++) {
            $this->assertOfficialHttpsUrl($url);
            if ($sink !== null) {
                file_put_contents($sink, '');
            }

            $options = ['allow_redirects' => false];
            if ($sink !== null) {
                $options['sink'] = $sink;
            }
            if ($maxBytes !== null) {
                $options['on_headers'] = function ($response) use ($maxBytes): void {
                    $declared = (int) ($response->getHeaderLine('Content-Length') ?: 0);
                    if ($declared > $maxBytes) {
                        throw new RuntimeException('O PDF DRE excede o tamanho máximo permitido.');
                    }
                };
                $options['progress'] = function ($downloadTotal, $downloadedBytes) use ($maxBytes): void {
                    if (($downloadTotal > 0 && $downloadTotal > $maxBytes) || $downloadedBytes > $maxBytes) {
                        throw new RuntimeException('O PDF DRE excede o tamanho máximo permitido.');
                    }
                };
            }

            $response = Http::withOptions($options)
                // Identify ourselves to the DRE the same way the external sources are
                // told who we are: an automated fetcher against a State site with no
                // contactable address is exactly what an operator blocks on sight.
                ->withHeaders(['User-Agent' => MidaOfficialHttpClient::USER_AGENT])
                ->connectTimeout((int) config('services.mida.dre.connect_timeout_seconds', 10))
                ->timeout((int) config('services.mida.dre.timeout_seconds', 30))
                ->get($url);

            if ($response->redirect()) {
                if ($redirects === 5) {
                    throw new RuntimeException('Demasiados redirecionamentos ao consultar o DRE.');
                }
                $url = $this->resolveRedirect($url, trim((string) $response->header('Location')));

                continue;
            }
            if (! $response->successful()) {
                throw new RuntimeException('Falha ao consultar o DRE (HTTP '.$response->status().').');
            }

            return $response;
        }

        throw new RuntimeException('Não foi possível consultar o DRE.');
    }

    private function assertOfficialHttpsUrl(string $url): void
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';
        $officialDestination = $host === self::FILES_HOST
            || ($host === self::ELI_HOST && $this->isSeriesOneEliPdfPath($path))
            || ($host === self::PORTAL_HOST && $this->isEliRedirectUrl($parts));
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ! $officialDestination
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || isset($parts['fragment'])
            || ($host !== self::PORTAL_HOST && isset($parts['query']))) {
            throw new RuntimeException('Redirecionamento DRE para um destino não autorizado.');
        }
    }

    private function resolveRedirect(string $current, string $location): string
    {
        if ($location === '') {
            throw new RuntimeException('O DRE devolveu um redirecionamento sem destino.');
        }
        if (str_starts_with($location, 'https://') || str_starts_with($location, 'http://')) {
            return $location;
        }
        if (str_starts_with($location, '/')) {
            $host = (string) parse_url($current, PHP_URL_HOST);

            return 'https://'.$host.$location;
        }

        $basePath = dirname((string) parse_url($current, PHP_URL_PATH));
        $host = (string) parse_url($current, PHP_URL_HOST);

        return 'https://'.$host.rtrim(str_replace('\\', '/', $basePath), '/').'/'.$location;
    }

    /** @return array<string, mixed>|null */
    private function buildItem(
        string $title,
        string $description,
        string $rawUrl,
        string $series,
        ?string $part,
        ?string $explicitOrigin = null,
    ): ?array {
        $url = $this->normalizePdfUrl($rawUrl, $series);
        $publishedAt = $this->dateFromTitle($title, $series);
        if ($url === null || $publishedAt === null) {
            return null;
        }

        $documentTitle = trim((string) preg_split('/\s+-\s+Diário da República\b/iu', $title, 2)[0]);
        $identifier = $this->officialIdentifier($documentTitle);
        if ($identifier === null) {
            return null;
        }

        $item = [
            'publication_channel' => 'DRE',
            'series' => $series,
            'part' => $part,
            'document_type' => $this->documentType($documentTitle),
            'official_identifier' => $identifier,
            'origin_institution' => $this->originInstitution($description, $series, $explicitOrigin),
            'representation_type' => parse_url($url, PHP_URL_HOST) === self::ELI_HOST ? 'DRE_ELI_PDF' : 'DRE_PDF',
            'title' => $title,
            'document_title' => $documentTitle,
            'description' => $description,
            'official_url' => $url,
            'source_key' => $this->stableSourceKey($series, $identifier, $publishedAt),
            'published_at' => $publishedAt,
        ];
        $item['relevance_categories'] = $this->relevance->categories($item);

        return $item['relevance_categories'] === [] ? null : $item;
    }

    private function isSeriesOneEliPdfPath(string $path): bool
    {
        return (bool) preg_match(
            '~^/eli/(?:lei|dec-lei|decregul)/[0-9a-z.-]+/\d{4}/\d{2}/\d{2}/p/dre/pt/pdf/?$~i',
            $path,
        );
    }

    /** @param array<string, mixed> $parts */
    private function isEliRedirectUrl(array $parts): bool
    {
        if (($parts['path'] ?? null) !== '/redirect/LinkELI.aspx' || ! isset($parts['query'])) {
            return false;
        }

        parse_str((string) $parts['query'], $query);

        return count($query) === 1
            && is_string($query['search'] ?? null)
            && $this->isSeriesOneEliPdfPath('/eli/'.$query['search']);
    }
}
