<?php

namespace App\Services\Mida\External;

use DOMDocument;
use DOMXPath;
use RuntimeException;

class MidaBdpSource implements MidaExternalSource
{
    private const HOSTS = ['www.bportugal.pt', 'bportugal.pt'];

    public function __construct(private readonly MidaOfficialHttpClient $http) {}

    public function key(): string
    {
        return 'bdp';
    }

    public function institution(): string
    {
        return 'Banco de Portugal';
    }

    public function discover(int $limit): array
    {
        $listingUrl = (string) config('services.mida.external.bdp.listing_url');

        $candidates = $this->parseListing(
            $this->http->getHtml($listingUrl, self::HOSTS),
            $listingUrl
        );

        $documents = [];
        foreach ($candidates as $candidate) {
            if (count($documents) >= min(max($limit, 1), 10)) {
                break;
            }
            $discoveryUrl = $candidate['official_url'];
            $isDirectPdf = (bool) preg_match('/\.pdf(?:\?|$)/i', $discoveryUrl);
            $pdfUrl = $this->resolvePdfUrl($discoveryUrl);
            if ($pdfUrl === null) {
                throw new RuntimeException('A página oficial do Banco de Portugal não contém um PDF oficial válido: '.$discoveryUrl);
            }

            $candidate['official_url'] = $pdfUrl;
            $candidate['source_page_url'] = $isDirectPdf ? $candidate['source_page_url'] : $discoveryUrl;
            $candidate['source_key'] = $this->stableSourceKey($isDirectPdf ? $pdfUrl : $discoveryUrl);
            $documents[$candidate['source_key']] = $candidate;
        }

        if ($documents === []) {
            throw new RuntimeException('O Banco de Portugal não devolveu Boletins Oficiais reconhecidos na página configurada.');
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
            $href = $anchor->getAttribute('href');
            if (! preg_match('/Boletim Oficial/iu', $title.$href)
                || (! str_contains($href, '/publicacao/boletim-oficial-') && ! preg_match('/\.pdf(?:\?|$)/i', $href))) {
                continue;
            }

            $url = $this->http->normalizeUrl($href, $baseUrl, self::HOSTS);
            if ($url === null || isset($items[$url])) {
                continue;
            }
            if ($title === '' || ! preg_match('/Boletim Oficial/iu', $title)) {
                $title = 'Boletim Oficial do Banco de Portugal';
            }

            $identifier = null;
            if (preg_match('/n\.?º?\s*([0-9]+\/[0-9]{4}(?:\s*[^,]*)?)/iu', $title, $match)) {
                $identifier = trim($match[1]);
            }

            $items[$url] = [
                'source' => $this->key(),
                'institution' => $this->institution(),
                'title' => $title,
                'description' => 'Publicação oficial do Banco de Portugal que reúne Instruções, Avisos, Cartas Circulares e outras informações oficiais.',
                'published_at' => null,
                'document_type' => 'Boletim Oficial',
                'official_identifier' => $identifier,
                'official_url' => $url,
                'source_page_url' => preg_match('/\.pdf(?:\?|$)/i', $url) ? $baseUrl : $url,
                'source_key' => $this->stableSourceKey($url),
            ];
        }

        return array_values($items);
    }

    public function downloadPdf(string $url): string
    {
        return $this->http->downloadPdf($url, self::HOSTS, $this->key());
    }

    public function resolvePdfUrl(string $url): ?string
    {
        if (preg_match('/\.pdf(?:\?|$)/i', $url)) {
            return $this->http->normalizeUrl($url, $url, self::HOSTS);
        }

        $xpath = $this->xpath($this->http->getHtml($url, self::HOSTS));
        foreach ($xpath->query('//a[@href]') as $anchor) {
            $href = $anchor->getAttribute('href');
            if (! preg_match('/\.pdf(?:\?|$)/i', $href)) {
                continue;
            }
            $pdfUrl = $this->http->normalizeUrl($href, $url, self::HOSTS);
            if ($pdfUrl !== null) {
                return $pdfUrl;
            }
        }

        return null;
    }

    private function stableSourceKey(string $url): string
    {
        $parts = parse_url($url);

        return hash('sha256', strtolower((string) ($parts['host'] ?? '')).(string) ($parts['path'] ?? ''));
    }

    private function xpath(string $html): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('A página oficial do Banco de Portugal não contém HTML válido.');
            }

            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
