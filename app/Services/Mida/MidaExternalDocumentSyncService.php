<?php

namespace App\Services\Mida;

use App\Models\MidaExternalDocument;
use App\Models\MidaDataSource;
use App\Services\Mida\External\MidaExternalPdfExtractor;
use App\Services\Mida\External\MidaExternalSource;
use App\Services\Mida\External\MidaExternalSourceRegistry;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class MidaExternalDocumentSyncService
{
    public function __construct(
        private readonly MidaExternalSourceRegistry $sources,
        private readonly MidaExternalPdfExtractor $extractor,
        private readonly MidaDocumentChunker $chunker,
        private readonly MidaEmbedder $embedder,
    ) {}

    /** @return array{source: string, found: int, ingested: int, skipped: int, failed: int, documents: list<array<string, mixed>>} */
    public function sync(string $sourceKey, int $limit = 5, bool $dryRun = false, bool $force = false): array
    {
        if (! in_array($sourceKey, ['dre', 'impic'], true)) {
            return $this->syncInternal($sourceKey, $limit, $dryRun, $force);
        }
        return MidaSourceState::run($sourceKey, $dryRun, fn () => $this->syncInternal($sourceKey, $limit, $dryRun, $force));
    }

    private function syncInternal(string $sourceKey, int $limit = 5, bool $dryRun = false, bool $force = false): array
    {
        $source = $this->sources->get($sourceKey);
        $items = $source->discover(min(max($limit, 1), 10));
        $summary = [
            'source' => $sourceKey,
            'found' => count($items),
            'ingested' => 0,
            'skipped' => 0,
            'failed' => 0,
            'documents' => [],
        ];

        foreach ($items as $item) {
            try {
                $result = $this->syncItem($source, $item, $dryRun, $force);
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
    private function syncItem(MidaExternalSource $source, array $item, bool $dryRun, bool $force): array
    {
        if (! $dryRun && in_array($item['source'], ['dre', 'impic'], true) && ! MidaDataSource::isEnabled($item['source'])) {
            return $this->result('skipped', $item, 0, null);
        }
        $path = null;
        try {
            $path = $source->downloadPdf($item['official_url']);
            $checksum = hash_file('sha256', $path);
            if (! is_string($checksum)) {
                throw new RuntimeException('Não foi possível calcular o checksum do documento oficial.');
            }

            $existing = MidaExternalDocument::where('source', $item['source'])
                ->where('source_key', $item['source_key'])
                ->first();
            if (! $force && $existing && hash_equals((string) $existing->checksum, $checksum)
                && $existing->chunk_count > 0
                && $existing->chunks()->whereNotNull('embedding')->count() === $existing->chunk_count) {
                if (! $dryRun) {
                    $existing->update(['last_seen_at' => now()]);
                }

                return $this->result('skipped', $item, $existing->chunk_count, $existing->page_count);
            }

            $extracted = $this->extractor->extract($path);
            $chunks = $this->chunker->chunk($extracted['text']);
            if ($chunks === []) {
                throw new RuntimeException('O documento oficial não produziu excertos indexáveis.');
            }

            if ($dryRun) {
                return $this->result('dry-run', $item, count($chunks), $extracted['page_count']);
            }

            $vectors = $this->embedder->embed(array_map(
                fn (array $chunk) => trim(($chunk['heading'] ? $chunk['heading']."\n" : '').$chunk['content']),
                $chunks
            ));
            if (count($vectors) !== count($chunks) || in_array([], $vectors, true)) {
                throw new RuntimeException('O serviço de embeddings não devolveu um vetor por excerto.');
            }

            if (! $dryRun && in_array($item['source'], ['dre', 'impic'], true) && ! MidaDataSource::isEnabled($item['source'])) {
                return $this->result('skipped', $item, 0, $extracted['page_count']);
            }

            DB::transaction(function () use ($item, $checksum, $extracted, $chunks, $vectors) {
                $document = MidaExternalDocument::where('source', $item['source'])
                    ->where('source_key', $item['source_key'])
                    ->lockForUpdate()
                    ->first();
                $document ??= new MidaExternalDocument([
                    'source' => $item['source'],
                    'source_key' => $item['source_key'],
                ]);
                $document->fill([
                    'institution' => $item['institution'],
                    'official_url' => $item['official_url'],
                    'source_page_url' => $item['source_page_url'] ?? null,
                    'title' => $item['title'],
                    'description' => $item['description'] ?? null,
                    'published_at' => $item['published_at'] ?? null,
                    'document_type' => $item['document_type'] ?? null,
                    'official_identifier' => $item['official_identifier'] ?? null,
                    // #844 — um OCR parcial (limite de páginas ou de tempo) não é dado
                    // como lido: guarda-se o texto que há, com um checksum que nunca
                    // coincide com o do ficheiro, e o sync seguinte volta a tentar.
                    'checksum' => ($extracted['complete'] ?? true) ? $checksum : self::incompleteChecksum($checksum),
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

            return $this->result('ingested', $item, count($chunks), $extracted['page_count']);
        } finally {
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }
        }
    }

    /** The stored checksum of a document whose text is incomplete: never equal to a file's sha256. */
    public static function incompleteChecksum(string $checksum): string
    {
        return hash('sha256', 'incomplete:'.$checksum);
    }

    /** @return array<string, mixed> */
    private function result(string $status, array $item, int $chunks, ?int $pages): array
    {
        return [
            'status' => $status,
            'institution' => $item['institution'],
            'title' => $item['title'],
            'published_at' => $item['published_at'] ?? null,
            'document_type' => $item['document_type'] ?? null,
            'official_identifier' => $item['official_identifier'] ?? null,
            'official_url' => $item['official_url'],
            'chunks' => $chunks,
            'pages' => $pages,
        ];
    }
}
