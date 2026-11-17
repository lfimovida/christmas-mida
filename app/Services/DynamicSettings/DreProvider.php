<?php

namespace App\Services\DynamicSettings;

use App\Services\Mida\MidaDreFeedClient;
use App\Services\Mida\MidaDrePdfExtractor;
use Illuminate\Support\Facades\Log;

class DreProvider
{
    public function __construct(private MidaDreFeedClient $feed, private MidaDrePdfExtractor $extractor) {}

    /** Reuse the official feed/PDF safety boundary; no embeddings or LLM. */
    public function observations(): iterable
    {
        foreach ($this->feed->fetch(50) as $item) {
            // The live feed is a bounded discovery window, not a historical archive.
            if (($item['series'] ?? null) !== 'I'
                || ! preg_match('/imposto|tribut|fisc|orçamento|\b(?:CIMT|IMT)\b/iu', $item['document_title'].' '.$item['description'])) {
                continue;
            }
            $path = null;
            try {
                $path = $this->feed->downloadPdf($item['official_url']);
                // Delimit the diploma when the official per-diploma ELI PDF supports it.
                $text = $this->extractor->extract($path,
                    $item['representation_type'] === 'DRE_ELI_PDF' ? $item['official_identifier'] : null)['text'];
                yield from $this->fromText($item, $text, hash_file('sha256', $path));
            } catch (\Throwable $exception) {
                Log::warning('Variáveis dinâmicas: documento DRE não analisado', [
                    'source_key' => $item['source_key'], 'error_type' => get_class($exception),
                ]);
                throw $exception;
            } finally {
                if (is_string($path) && is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    /** A possible legislative change is a notice, never an inferred fiscal value. */
    public function fromText(array $item, string $text, string $hash): array
    {
        $observations = [];
        foreach ([
            'imt_hpp_continente' => '/imposto\s+municipal\s+sobre\s+(?:as\s+)?transmissões\s+onerosas|\bCIMT\b|(?:escalões|taxas?|tributação).{0,80}\bIMT\b/isu',
            'selo' => '/imposto\s+(?:do|de)\s+selo|\bCIS\b(?=.{0,80}selo)/iu',
        ] as $key => $pattern) {
            if (! preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            // Convert byte offsets to character counts before slicing UTF-8 evidence.
            $start = max(0, mb_strlen(substr($text, 0, $match[0][1])) - 150);
            $evidence = mb_substr($text, $start, 800);
            $observations[] = [
                'provider' => 'dre', 'variable_key' => $key, 'value' => null,
                'unit' => 'review_required', 'source_url' => $item['official_url'],
                'source_identifier' => $item['official_identifier'],
                // A legislative notice has a publication reference, not a rate period.
                'reference_date' => $item['published_at'], 'publication_date' => $item['published_at'],
                'fetched_at' => now('UTC')->toIso8601String(),
                'metadata' => [
                    'diploma' => $item['official_identifier'], 'title' => $item['document_title'],
                    'evidence' => $evidence, 'raw_hash' => $hash, 'effective_date' => null,
                    'reason' => 'Menção fiscal detetada — revisão necessária; não prova alteração nem vigência.',
                ],
            ];
        }

        return $observations;
    }
}
