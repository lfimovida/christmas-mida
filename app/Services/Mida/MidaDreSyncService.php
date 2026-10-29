<?php

namespace App\Services\Mida;

use App\Models\MidaDreDocument;
use App\Models\MidaDataSource;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class MidaDreSyncService
{
    public function __construct(
        private readonly MidaDreFeedClient $feed,
        private readonly MidaDrePdfExtractor $extractor,
        private readonly MidaDocumentChunker $chunker,
        private readonly MidaEmbedder $embedder,
    ) {}

    /** @return array{found: int, ingested: int, skipped: int, failed: int, documents: list<array<string, mixed>>} */
    public function sync(int $limit = 10, bool $dryRun = false, bool $force = false, ?string $manifest = null): array
    {
        return MidaSourceState::run('dre', $dryRun, fn () => $this->syncInternal($limit, $dryRun, $force, $manifest));
    }

    private function syncInternal(int $limit = 10, bool $dryRun = false, bool $force = false, ?string $manifest = null): array
    {
        $limit = min(max($limit, 1), 50);
        $items = $manifest === null
            ? $this->feed->fetch($limit)
            : $this->feed->fetchManifest($manifest, $limit);
        $summary = [
            'found' => count($items),
            'ingested' => 0,
            'skipped' => 0,
            'failed' => 0,
            'documents' => [],
        ];

        foreach ($items as $item) {
            try {
                $result = $this->syncItem($item, $dryRun, $force);
                $summary[$result['status'] === 'skipped' ? 'skipped' : 'ingested']++;
                $summary['documents'][] = $result;
            } catch (Throwable $exception) {
                $summary['failed']++;
                $summary['documents'][] = [
                    'status' => 'failed',
                    'title' => $item['title'],
                    'official_url' => $item['official_url'],
                    'error' => $exception->getMessage(),
                ];
            }
        }

        return $summary;
    }

    /** @return array<string, mixed> */
    private function syncItem(array $item, bool $dryRun, bool $force): array
    {
        if (! $dryRun && ! MidaDataSource::isEnabled('dre')) {
            return $this->result('skipped', $item, 0, null, 0);
        }
        $path = null;
        try {
            $path = $this->feed->downloadPdf($item['official_url']);
            $bytes = filesize($path);
            if (! is_int($bytes)) {
                throw new RuntimeException('Não foi possível determinar o tamanho do PDF DRE.');
            }
            $checksum = hash_file('sha256', $path);
            if (! is_string($checksum)) {
                throw new RuntimeException('Não foi possível calcular o checksum do PDF DRE.');
            }

            if (! $dryRun) {
                $existing = MidaDreDocument::where('source_key', $item['source_key'])->first();
                if (! $force && $existing && hash_equals((string) $existing->checksum, $checksum)
                    && $existing->chunk_count > 0
                    && $existing->chunks()->whereNotNull('embedding')->count() === $existing->chunk_count) {
                    $existing->update(['last_seen_at' => now()]);

                    return $this->result('skipped', $item, $existing->chunk_count, $existing->page_count, $bytes);
                }
            }

            $identifier = $item['representation_type'] === 'DRE_ELI_PDF'
                ? $item['official_identifier']
                : null;
            $extracted = $this->extractor->extract($path, $identifier);
            $chunks = $this->chunker->chunk($extracted['text']);
            if ($chunks === []) {
                throw new RuntimeException('O PDF DRE não produziu excertos indexáveis.');
            }

            if ($dryRun) {
                return $this->result('dry-run', $item, count($chunks), $extracted['page_count'], $bytes);
            }

            $vectors = $this->embedder->embed(array_map(
                fn (array $chunk) => trim(($chunk['heading'] ? $chunk['heading']."\n" : '').$chunk['content']),
                $chunks
            ));
            if (count($vectors) !== count($chunks) || in_array([], $vectors, true)) {
                throw new RuntimeException('O serviço de embeddings não devolveu um vetor por excerto DRE.');
            }

            if (! MidaDataSource::isEnabled('dre')) {
                return $this->result('skipped', $item, 0, $extracted['page_count'], $bytes);
            }

            DB::transaction(function () use ($item, $checksum, $extracted, $chunks, $vectors) {
                $document = MidaDreDocument::where('source_key', $item['source_key'])->lockForUpdate()->first();
                $document ??= new MidaDreDocument(['source_key' => $item['source_key']]);
                $document->fill([
                    'publication_channel' => $item['publication_channel'],
                    'series' => $item['series'],
                    'part' => $item['part'],
                    'document_type' => $item['document_type'],
                    'official_identifier' => $item['official_identifier'],
                    'origin_institution' => $item['origin_institution'],
                    'representation_type' => $item['representation_type'],
                    'relevance_categories' => $item['relevance_categories'],
                    'official_url' => $item['official_url'],
                    'title' => $item['title'],
                    'description' => $item['description'],
                    'published_at' => $item['published_at'],
                    'checksum' => $checksum,
                    'page_count' => $extracted['page_count'],
                    'chunk_count' => count($chunks),
                    'last_seen_at' => now(),
                    'ingested_at' => now(),
                ])->save();

                $document->chunks()->delete();
                foreach ($chunks as $index => $chunk) {
                    $document->chunks()->create([
                        'chunk_index' => $index,
                        'heading' => $chunk['heading'],
                        'content' => $chunk['content'],
                        'token_estimate' => $this->chunker->estimateTokens($chunk['content']),
                        'embedding' => $vectors[$index],
                    ]);
                }
            });

            return $this->result('ingested', $item, count($chunks), $extracted['page_count'], $bytes);
        } finally {
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }
        }
    }

    /** @return array<string, mixed> */
    private function result(string $status, array $item, int $chunks, ?int $pages, int $bytes): array
    {
        return [
            'status' => $status,
            'title' => $item['title'],
            'publication_channel' => $item['publication_channel'],
            'series' => $item['series'],
            'part' => $item['part'],
            'document_type' => $item['document_type'],
            'official_identifier' => $item['official_identifier'],
            'origin_institution' => $item['origin_institution'],
            'representation_type' => $item['representation_type'],
            'relevance_categories' => $item['relevance_categories'],
            'published_at' => $item['published_at'],
            'official_url' => $item['official_url'],
            'chunks' => $chunks,
            'pages' => $pages,
            'bytes' => $bytes,
        ];
    }
}
