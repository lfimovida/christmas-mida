<?php

namespace App\Services\Mida\External;

use DOMDocument;
use DOMXPath;
use RuntimeException;

class MidaAsfSource implements MidaExternalSource
{
    private const HOSTS = ['www.asf.com.pt', 'asf.com.pt'];

    public function __construct(private readonly MidaOfficialHttpClient $http) {}

    public function key(): string
    {
        return 'asf';
    }

    public function institution(): string
    {
        return 'Autoridade de Supervisão de Seguros e Fundos de Pensões';
    }

    public function discover(int $limit): array
    {
        $candidates = [];
        foreach ((array) config('services.mida.external.asf.listing_urls', []) as $listingUrl) {
            $candidates = array_merge($candidates, $this->parseListing(
                $this->http->getHtml($listingUrl, self::HOSTS),
                $listingUrl
            ));
        }

        $candidates = collect($candidates)
            ->unique('source_page_url')
            ->sortByDesc(fn (array $item) => $item['published_at'] ?? '')
            ->values();

        $documents = [];
        foreach ($candidates as $candidate) {
            if (count($documents) >= min(max($limit, 1), 10)) {
                break;
            }

            $pdfUrl = $this->resolvePdfUrl($candidate['source_page_url']);
            if ($pdfUrl === null || isset($documents[$pdfUrl])) {
                continue;
            }

            $documents[$pdfUrl] = $candidate + [
                'source' => $this->key(),
                'institution' => $this->institution(),
                'official_url' => $pdfUrl,
                'source_key' => $this->stableSourceKey($candidate['source_page_url']),
            ];
        }

        if ($documents === []) {
            throw new RuntimeException('A ASF não devolveu documentos reconhecidos nas páginas oficiais configuradas.');
        }

        return array_values($documents);
    }

    /** @return list<array<string, mixed>> */
    public function parseListing(string $html, string $baseUrl): array
    {
        $xpath = $this->xpath($html);
        $items = [];
        foreach ($xpath->query('//a[@href]') as $anchor) {
            $title = trim((string) preg_replace('/\s+/u', ' ', $anchor->textContent));
            if (! preg_match('/^(?:Norma(?: Regulamentar)?|Circular|Carta[- ]Circular|Orientaç(?:ão|ões)|Recomendaç(?:ão|ões))\b/iu', $title)) {
                continue;
            }
            $url = $this->http->normalizeUrl($anchor->getAttribute('href'), $baseUrl, self::HOSTS);
            if ($url === null || (! str_contains($url, '/d/asset-library-') && ! str_contains($url, '/documents/'))) {
                continue;
            }

            $items[] = [
                'title' => $title,
                'description' => null,
                'published_at' => MidaExternalMetadata::dateFromPortugueseTitle($title),
                'document_type' => MidaExternalMetadata::type($title),
                'official_identifier' => MidaExternalMetadata::identifier($title),
                'source_page_url' => $url,
            ];
        }

        return $items;
    }

    public function downloadPdf(string $url): string
    {
        return $this->http->downloadPdf($url, self::HOSTS, $this->key());
    }

    public function stableSourceKey(string $url): string
    {
        $parts = parse_url($url);

        return hash('sha256', strtolower((string) ($parts['host'] ?? '')).(string) ($parts['path'] ?? ''));
    }

    private function resolvePdfUrl(string $detailUrl): ?string
    {
        if (str_contains($detailUrl, '/documents/') || preg_match('/\.pdf(?:\?|$)/i', $detailUrl)) {
            return $detailUrl;
        }

        $xpath = $this->xpath($this->http->getHtml($detailUrl, self::HOSTS));
        foreach ($xpath->query('//a[@href]') as $anchor) {
            $text = trim((string) preg_replace('/\s+/u', ' ', $anchor->textContent));
            $href = $anchor->getAttribute('href');
            if (! preg_match('/download\s*pdf/iu', $text) && ! preg_match('/\.pdf(?:\/|\?|$)/i', $href)) {
                continue;
            }
            $url = $this->http->normalizeUrl($href, $detailUrl, self::HOSTS);
            if ($url !== null) {
                return $url;
            }
        }

        return null;
    }

    private function xpath(string $html): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('A página oficial da ASF não contém HTML válido.');
            }

            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
