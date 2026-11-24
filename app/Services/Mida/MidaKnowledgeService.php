<?php

namespace App\Services\Mida;

use App\Models\MidaDocumentChunk;
use Illuminate\Support\Collection;

/**
 * Semantic retrieval over the RVS product-docs knowledge base.
 *
 * The corpus is tiny (a handful of documents → a few hundred chunks), so we
 * embed the query and brute-force cosine similarity in PHP rather than standing
 * up a vector database. If it ever grows past a few thousand chunks, swap this
 * for a proper ANN index — the public API can stay the same.
 */
class MidaKnowledgeService
{
    public function __construct(private readonly MidaEmbedder $embedder)
    {
    }

    /** True once at least one chunk has been ingested. */
    public function hasDocuments(): bool
    {
        return MidaDocumentChunk::whereNotNull('embedding')->exists();
    }

    /**
     * Return the top-k most relevant passages for a natural-language query.
     *
     * @return list<array{heading: ?string, content: string, score: float, citation: string, doc_type: string, product: string}>
     */
    public function search(string $query, ?int $topK = null, ?float $minScore = null): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $topK = $topK ?? (int) config('services.mida.knowledge.top_k', 5);
        $minScore = $minScore ?? (float) config('services.mida.knowledge.min_score', 0.25);

        // LF-101135 — null: o Azure falhou e a segunda via está ligada (por palavras).
        $queryVector = MidaKeywordSearch::queryVector($this->embedder, $query, 'product_docs');
        if ($queryVector === []) {
            return [];
        }
        $queryNorm = $queryVector === null ? 1.0 : $this->norm($queryVector);
        if ($queryNorm == 0.0) {
            return [];
        }
        $keyword = $queryVector === null;
        if ($keyword) {
            $minScore = MidaKeywordSearch::minScore();
        }

        return MidaDocumentChunk::with('document')
            ->whereNotNull('embedding')
            ->get()
            ->map(function (MidaDocumentChunk $chunk) use ($queryVector, $queryNorm, $keyword, $query) {
                $score = $keyword
                    ? MidaKeywordSearch::score($query, $chunk->heading.' '.$chunk->content)
                    : $this->cosine($queryVector, $queryNorm, $chunk->embedding ?? []);

                return [
                    'heading' => $chunk->heading,
                    'content' => $chunk->content,
                    'score' => $score,
                    'citation' => optional($chunk->document)->citation() ?? 'Documento',
                    'doc_type' => optional($chunk->document)->doc_type ?? '',
                    'product' => optional($chunk->document)->product ?? '',
                ] + ($keyword ? ['match' => MidaKeywordSearch::MATCH] : []);
            })
            ->filter(fn (array $r) => $r['score'] >= $minScore)
            ->sortByDesc('score')
            ->take($topK)
            ->values()
            ->all();
    }

    private function cosine(array $queryVector, float $queryNorm, array $vector): float
    {
        if ($vector === []) {
            return 0.0;
        }

        $dot = 0.0;
        foreach ($queryVector as $i => $q) {
            $dot += $q * ($vector[$i] ?? 0.0);
        }

        $norm = $this->norm($vector);
        if ($norm == 0.0) {
            return 0.0;
        }

        return $dot / ($queryNorm * $norm);
    }

    private function norm(array $vector): float
    {
        $sum = 0.0;
        foreach ($vector as $v) {
            $sum += $v * $v;
        }

        return sqrt($sum);
    }
}
