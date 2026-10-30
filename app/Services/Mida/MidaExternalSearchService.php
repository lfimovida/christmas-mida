<?php

namespace App\Services\Mida;

use App\Models\MidaExternalDocumentChunk;
use App\Models\MidaDataSource;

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

        $queryVector = $this->embedder->embedOne($query);
        if ($source === 'impic' && ! MidaDataSource::isEnabled($source)) {
            return [];
        }
        $queryNorm = $this->norm($queryVector);
        if ($queryVector === [] || $queryNorm == 0.0) {
            return [];
        }

        $topK ??= (int) config('services.mida.external.top_k', 5);
        $minScore ??= (float) config('services.mida.external.min_score', 0.25);

        return MidaExternalDocumentChunk::with('document')
            ->whereHas('document', fn ($builder) => $builder->where('source', $source))
            ->whereNotNull('embedding')
            ->get()
            ->map(function (MidaExternalDocumentChunk $chunk) use ($queryVector, $queryNorm) {
                $document = $chunk->document;

                return [
                    'institution' => $document?->institution ?? '',
                    'title' => $document?->title ?? '',
                    'published_at' => $document?->published_at?->format('Y-m-d'),
                    'document_type' => $document?->document_type,
                    'official_identifier' => $document?->official_identifier,
                    'official_url' => $document?->official_url ?? '',
                    'heading' => $chunk->heading,
                    'excerpt' => $chunk->content,
                    'score' => $this->cosine($queryVector, $queryNorm, $chunk->embedding ?? []),
                ];
            })
            ->filter(fn (array $result) => $result['score'] >= $minScore)
            ->sortByDesc('score')
            ->take(max(1, min($topK, 8)))
            ->values()
            ->all();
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
