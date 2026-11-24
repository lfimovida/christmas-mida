<?php

namespace App\Services\Mida;

use App\Models\MidaDreDocumentChunk;
use App\Models\MidaDataSource;

class MidaDreSearchService
{
    public function __construct(private readonly MidaEmbedder $embedder) {}

    public function availability(): string
    {
        if (! MidaDataSource::isEnabled('dre')) {
            return 'disabled';
        }

        return $this->hasDocuments() ? 'ready' : 'no_corpus';
    }

    public function hasDocuments(): bool
    {
        if (! MidaDataSource::isEnabled('dre')) {
            return false;
        }
        return MidaDreDocumentChunk::whereNotNull('embedding')->exists();
    }

    /** @return list<array<string, mixed>> */
    public function search(
        string $query,
        ?int $topK = null,
        ?float $minScore = null,
        ?string $originInstitution = null,
    ): array {
        $query = trim($query);
        if (! MidaDataSource::isEnabled('dre')) {
            return [];
        }
        if ($query === '') {
            return [];
        }

        $officialIdentifier = $this->officialIdentifierIn($query);
        if ($officialIdentifier !== null && ! MidaDreDocumentChunk::whereHas(
            'document',
            fn ($builder) => $builder->where('official_identifier', $officialIdentifier)
        )->exists()) {
            return [];
        }

        // LF-101135 — null: the Azure embeddings failed and the keyword path is on.
        $queryVector = MidaKeywordSearch::queryVector($this->embedder, $query, 'dre');
        if (! MidaDataSource::isEnabled('dre')) {
            return [];
        }
        $keyword = $queryVector === null;
        $queryNorm = $keyword ? 1.0 : $this->norm($queryVector);
        if ($queryVector === [] || $queryNorm == 0.0) {
            return [];
        }

        $topK ??= (int) config('services.mida.dre.top_k', 5);
        $minScore ??= (float) config('services.mida.dre.min_score', 0.25);
        if ($keyword) {
            $minScore = MidaKeywordSearch::minScore();
        }

        return MidaDreDocumentChunk::with('document')
            ->whereNotNull('embedding')
            ->when($originInstitution !== null, fn ($builder) => $builder->whereHas(
                'document',
                fn ($query) => $query->where('origin_institution', $originInstitution)
            ))
            ->when($officialIdentifier !== null, fn ($builder) => $builder->whereHas(
                'document',
                fn ($query) => $query->where('official_identifier', $officialIdentifier)
            ))
            ->get()
            ->map(function (MidaDreDocumentChunk $chunk) use ($queryVector, $queryNorm, $keyword, $query) {
                $document = $chunk->document;

                return [
                    'publication_channel' => $document?->publication_channel ?? 'DRE',
                    'series' => $document?->series,
                    'part' => $document?->part,
                    'document_type' => $document?->document_type,
                    'official_identifier' => $document?->official_identifier,
                    'origin_institution' => $document?->origin_institution,
                    'representation_type' => $document?->representation_type ?? 'DRE_PDF',
                    'relevance_categories' => $document?->relevance_categories ?? [],
                    'title' => $document?->title ?? 'Diário da República',
                    'published_at' => $document?->published_at?->format('Y-m-d') ?? '',
                    'official_url' => $document?->official_url ?? '',
                    'heading' => $chunk->heading,
                    'excerpt' => $chunk->content,
                    'score' => $keyword
                        ? MidaKeywordSearch::score($query, ($document?->title ?? '').' '.$chunk->heading.' '.$chunk->content)
                        : $this->cosine($queryVector, $queryNorm, $chunk->embedding ?? []),
                ] + ($keyword ? ['match' => MidaKeywordSearch::MATCH] : []);
            })
            ->filter(fn (array $result) => $result['score'] >= $minScore)
            ->sortByDesc('score')
            ->take(max(1, min($topK, 8)))
            ->values()
            ->all();
    }

    private function officialIdentifierIn(string $query): ?string
    {
        return preg_match('/\b(?:Decreto-Lei|Lei(?: Orgânica)?)\s+n\.º\s+\d+(?:-[A-Z])?\/\d{4}(?:-[A-Z])?/iu', $query, $matches)
            ? $matches[0]
            : null;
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
