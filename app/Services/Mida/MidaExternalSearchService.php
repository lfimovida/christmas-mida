<?php

namespace App\Services\Mida;

use App\Models\MidaDataSource;
use App\Models\MidaExternalDocumentChunk;
use Illuminate\Support\Str;

class MidaExternalSearchService
{
    public function __construct(private readonly MidaEmbedder $embedder) {}

    public function availability(string $source): string
    {
        if ($source === 'impic' && ! MidaDataSource::isEnabled($source)) {
            return 'disabled';
        }

        return $this->hasDocuments($source) ? 'ready' : 'no_corpus';
    }

    public function hasDocuments(string $source): bool
    {
        if ($source === 'impic' && ! MidaDataSource::isEnabled($source)) {
            return false;
        }

        return MidaExternalDocumentChunk::whereHas('document', fn ($query) => $query->where('source', $source))
            ->whereNotNull('embedding')
            ->exists();
    }

    /** @return list<array<string, mixed>> */
    public function search(string $source, string $query, ?int $topK = null, ?float $minScore = null): array
    {
        $query = trim($query);
        if ($source === 'impic' && ! MidaDataSource::isEnabled($source)) {
            return [];
        }
        if ($query === '') {
            return [];
        }

        // LF-101135 — null: the Azure embeddings failed and the keyword path is on.
        $queryVector = MidaKeywordSearch::queryVector($this->embedder, $query, $source);
        if ($source === 'impic' && ! MidaDataSource::isEnabled($source)) {
            return [];
        }
        $keyword = $queryVector === null;
        $queryNorm = $keyword ? 1.0 : $this->norm($queryVector);
        if ($queryVector === [] || $queryNorm == 0.0) {
            return [];
        }

        $topK ??= (int) config('services.mida.external.top_k', 5);
        $minScore ??= (float) config('services.mida.external.min_score', 0.25);
        if ($keyword) {
            $minScore = MidaKeywordSearch::minScore();
        }

        // LF-1818 — «Circular 02/IMPIC/2020» got the 2019/2025 texts: the 2020
        // circular's chunks never carry the year (heading «N.º 02/IMPIC/»), so
        // by similarity alone the newer BCFT circulars win. A document the user
        // names by its identifier comes first, whatever its similarity.
        $named = self::identifierKeys($query);

        return MidaExternalDocumentChunk::with('document')
            ->whereHas('document', fn ($builder) => $builder->where('source', $source))
            ->whereNotNull('embedding')
            ->get()
            ->map(function (MidaExternalDocumentChunk $chunk) use ($queryVector, $queryNorm, $named, $keyword, $query) {
                $document = $chunk->document;

                return [
                    'identifier_match' => $named !== [] && array_intersect($named, self::documentKeys($document?->official_identifier, $document?->title)) !== [],
                    'institution' => $document?->institution ?? '',
                    'title' => $document?->title ?? '',
                    'published_at' => $document?->published_at?->format('Y-m-d'),
                    'document_type' => $document?->document_type,
                    'official_identifier' => $document?->official_identifier,
                    'official_url' => $document?->official_url ?? '',
                    'heading' => $chunk->heading,
                    'excerpt' => $chunk->content,
                    'score' => $keyword
                        ? MidaKeywordSearch::score($query, ($document?->title ?? '').' '.$chunk->heading.' '.$chunk->content)
                        : $this->cosine($queryVector, $queryNorm, $chunk->embedding ?? []),
                ] + ($keyword ? ['match' => MidaKeywordSearch::MATCH] : []);
            })
            ->filter(fn (array $result) => $result['identifier_match'] || $result['score'] >= $minScore)
            ->sortBy([['identifier_match', 'desc'], ['score', 'desc']])
            ->take(max(1, min($topK, 8)))
            ->values()
            ->all();
    }

    /**
     * Official identifiers named in a text, as comparable keys: «02/IMPIC/2020»,
     * «nº 2/IMPIC/2020/BCFT» → «2/impic/2020»; «Aviso n.º 1/2022» → «aviso:1/2022»
     * (a bare number/year only counts with its document type, «NR» or a «-R»
     * suffix: «NR 13/2020-R», «13/2020-R» → «norma:13/2020»). Leading zeros
     * are not significant; the year always is.
     *
     * @return list<string>
     */
    public static function identifierKeys(?string $text): array
    {
        $ascii = strtolower((string) Str::ascii((string) $text));
        $keys = [];
        preg_match_all('~\b0*(\d{1,4})\s*/\s*([a-z]{2,12})\s*/\s*((?:19|20)\d{2})\b~', $ascii, $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            $keys[] = $part[1].'/'.$part[2].'/'.$part[3];
        }
        preg_match_all('~\b(aviso|instrucao|norma|nr|circular|regulamento)\b[^/\d]{0,40}0*(\d{1,4})\s*/\s*((?:19|20)\d{2})\b(?!\s*/)~', $ascii, $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            $keys[] = ($part[1] === 'nr' ? 'norma' : $part[1]).':'.$part[2].'/'.$part[3];
        }
        // LF-101012 — «13/2020-R» alone is an ASF Norma Regulamentar.
        preg_match_all('~\b0*(\d{1,4})\s*/\s*((?:19|20)\d{2})\s*-\s*r\b~', $ascii, $parts, PREG_SET_ORDER);
        foreach ($parts as $part) {
            $keys[] = 'norma:'.$part[1].'/'.$part[2];
        }

        return array_values(array_unique($keys));
    }

    /** @return list<string> */
    private static function documentKeys(?string $identifier, ?string $title): array
    {
        return self::identifierKeys(trim(($identifier ?? '').' '.($title ?? '')));
    }

    private function cosine(array $left, float $leftNorm, array $right): float
    {
        if ($right === []) {
            return 0.0;
        }
        $dot = 0.0;
        foreach ($left as $index => $value) {
            $dot += $value * ($right[$index] ?? 0.0);
        }
        $rightNorm = $this->norm($right);

        return $rightNorm == 0.0 ? 0.0 : $dot / ($leftNorm * $rightNorm);
    }

    private function norm(array $vector): float
    {
        return sqrt(array_sum(array_map(fn ($value) => $value * $value, $vector)));
    }
}
