<?php

namespace App\Services\Mida;

use App\Models\MidaInternalDocumentChunk;

/** Retrieval of shared LF knowledge. It does not read customer/process documents. */
class MidaInternalSearchService
{
    public function __construct(private readonly MidaEmbedder $embedder) {}

    /** Availability describes metadata only; disabled content is never searched. */
    public function availability(): array
    {
        $sources = \App\Models\MidaDataSource::where('type', 'internal_document')->get(['name', 'enabled']);
        $disabled = $sources->where('enabled', false)->pluck('name')->values()->all();
        $hasEnabled = $sources->contains('enabled', true);
        $hasCorpus = $hasEnabled && MidaInternalDocumentChunk::whereNotNull('embedding')
            ->whereHas('document', fn ($q) => $q->where('status', 'success')
                ->whereHas('source', fn ($s) => $s->where('type', 'internal_document')->where('enabled', true)))
            ->exists();

        return [
            'status' => ! $hasEnabled && $disabled !== [] ? 'disabled' : ($hasCorpus ? 'ready' : 'no_corpus'),
            'disabled_sources' => $disabled,
        ];
    }

    public function search(string $query, int $limit = 5): array
    {
        if (trim($query) === '' || ! config('services.mida.enabled')) {
            return [];
        }
        $chunks = MidaInternalDocumentChunk::with('document.source')
            ->whereHas('document', fn ($q) => $q->where('status', 'success')
                ->whereHas('source', fn ($s) => $s->where('type', 'internal_document')->where('enabled', true)))
            ->whereNotNull('embedding')->get();
        if ($chunks->isEmpty()) {
            return [];
        }
        $vector = $this->embedder->embedOne(trim($query));
        $norm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $vector)));
        if ($norm == 0.0) {
            return [];
        }
        $minScore = (float) config('services.mida.knowledge.min_score', 0.25);

        // Resolve active sources again after the network call: disable takes effect
        // even if it happened while query embeddings were being generated.
        $activeDocuments = \App\Models\MidaInternalDocument::whereIn('id', $chunks->pluck('document_id')->unique())
            ->where('status', 'success')
            ->whereHas('source', fn ($s) => $s->where('type', 'internal_document')->where('enabled', true))
            ->pluck('id')->flip()->all();

        return $chunks->filter(fn ($chunk) => isset($activeDocuments[$chunk->document_id]))
            ->map(function ($chunk) use ($vector, $norm) {
                $embedding = $chunk->embedding ?? [];
                $otherNorm = sqrt(array_sum(array_map(fn ($v) => $v * $v, $embedding)));
                $dot = 0.0;
                foreach ($vector as $i => $value) {
                    $dot += $value * ($embedding[$i] ?? 0.0);
                }
                $document = $chunk->document;

                return [
                    'source_id' => $document->source_id,
                    'source' => $document->source->name,
                    'document_id' => $document->id,
                    'document' => $document->title,
                    'filename' => $document->filename,
                    'citation' => 'L&F: '.$document->source->name.' — '.$document->title,
                    'heading' => $chunk->heading,
                    'excerpt' => $chunk->content,
                    'score' => $otherNorm == 0.0 ? 0.0 : $dot / ($norm * $otherNorm),
                ];
            })->filter(fn ($result) => $result['score'] >= $minScore)
            ->sortByDesc('score')->take(max(1, min($limit, 8)))->values()->all();
    }
}
