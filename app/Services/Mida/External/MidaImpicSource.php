<?php

namespace App\Services\Mida\External;

use DOMDocument;
use DOMXPath;
use RuntimeException;

class MidaImpicSource implements MidaExternalSource
{
    private const HOSTS = ['www.impic.pt', 'impic.pt'];

    public function __construct(private readonly MidaOfficialHttpClient $http) {}

    public function key(): string
    {
        return 'impic';
    }

    public function institution(): string
    {
        return 'Instituto dos Mercados Públicos, do Imobiliário e da Construção';
    }

    public function discover(int $limit): array
    {
        $documents = [];
        foreach ((array) config('services.mida.external.impic.listing_urls', []) as $listingUrl) {
            foreach ($this->parseListing($this->http->getHtml($listingUrl, self::HOSTS), $listingUrl) as $item) {
                $documents[$item['official_url']] = $item;
            }
        }

        if ($documents === []) {
            throw new RuntimeException('O IMPIC não devolveu documentos reconhecidos nas páginas oficiais configuradas.');
        }

        return collect($documents)
            ->sortByDesc(fn (array $item) => $item['published_at'] ?? '')
            ->take(min(max($limit, 1), 10))
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>> */
    public function parseListing(string $html, string $baseUrl): array
    {
        $xpath = $this->xpath($html);
        $items = [];
        foreach ($xpath->query('//a[@href]') as $anchor) {
            $title = trim((string) preg_replace('/\s+/u', ' ', $anchor->textContent));
            if (! preg_match('/^(?:Circular Informativa|Orientaç(?:ão|ões) Gen[ée]rica|Ficha T[ée]cnica)\b/iu', $title)) {
                continue;
            }
            $url = $this->http->normalizeUrl($anchor->getAttribute('href'), $baseUrl, self::HOSTS);
            if ($url === null || ! preg_match('/\.pdf(?:\?|$)/i', $url)) {
                continue;
            }

            $items[] = [
                'source' => $this->key(),
                'institution' => $this->institution(),
                'title' => $title,
                'description' => null,
                'published_at' => MidaExternalMetadata::dateFromPortugueseTitle($title),
                'document_type' => MidaExternalMetadata::type($title),
                'official_identifier' => MidaExternalMetadata::identifier($title),
                'official_url' => $url,
                'source_page_url' => $baseUrl,
                'source_key' => hash('sha256', $url),
            ];
        }

        return $items;
    }

    public function downloadPdf(string $url): string
    {
        return $this->http->downloadPdf($url, self::HOSTS, $this->key());
    }

    private function xpath(string $html): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;
            if (! $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
                throw new RuntimeException('A página oficial do IMPIC não contém HTML válido.');
            }

            return new DOMXPath($dom);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
