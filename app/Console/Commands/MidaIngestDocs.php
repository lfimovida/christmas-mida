<?php

namespace App\Console\Commands;

use App\Models\MidaDocument;
use App\Services\Mida\MidaDocumentChunker;
use App\Services\Mida\MidaEmbedder;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Ingests Real Vida Seguros product documents (IPC / Condições Gerais) into
 * Mida's knowledge base: extract → chunk → embed → upsert.
 *
 * Idempotent: a document is re-ingested only when its file checksum changes
 * (e.g. RVS ships a new version) or --force is passed.
 *
 *   php artisan mida:ingest-docs
 *   php artisan mida:ingest-docs resources/mida-docs --force
 */
class MidaIngestDocs extends Command
{
    protected $signature = 'mida:ingest-docs
                            {path? : Directory of PDFs (default: resources/mida-docs)}
                            {--force : Re-embed even if the file is unchanged}
                            {--dry-run : Parse and chunk without embedding or saving}';

    protected $description = 'Ingest RVS product documents (IPC/CG) into Mida\'s knowledge base';

    /** code (normalized, no separators) => friendly product name. */
    private const PRODUCT_MAP = [
        'RSSAUDE' => 'REAL Seguro de Saúde',
        'RSSAUDEUNICO' => 'REAL Seguro de Saúde - ÚNICO',
        'RSAPGLOBAL' => 'REAL Seguro de Acidentes Pessoais GLOBAL',
        'REALSAPGLOBAL' => 'REAL Seguro de Acidentes Pessoais GLOBAL',
        'RSVPLENO' => 'REAL Seguro Vida Pleno',
        'RSVH2022' => 'REAL Seguro Vida Habitação',
        'RSVH' => 'REAL Seguro Vida Habitação',
    ];

    public function handle(MidaDocumentChunker $chunker, MidaEmbedder $embedder): int
    {
        $path = $this->argument('path') ?: base_path('resources/mida-docs');
        $path = rtrim($path, '/');

        if (! is_dir($path)) {
            $this->error("Diretório não encontrado: {$path}");

            return Command::FAILURE;
        }

        $files = collect(glob($path . '/*.pdf'))->sort()->values();
        if ($files->isEmpty()) {
            $this->warn("Sem PDFs em {$path}.");

            return Command::SUCCESS;
        }

        $this->info("Encontrados {$files->count()} documentos em {$path}.");
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        $ingested = 0;
        $skipped = 0;

        foreach ($files as $file) {
            $filename = basename($file);
            $meta = $this->parseFilename($filename);
            if ($meta === null) {
                $this->warn("  ⚠ Nome não reconhecido, ignorado: {$filename}");
                continue;
            }

            $checksum = hash_file('sha256', $file);

            if (! $dryRun) {
                $existing = MidaDocument::where('slug', $meta['slug'])->first();
                if ($existing && $existing->checksum === $checksum && ! $force) {
                    $this->line("  • {$meta['slug']} inalterado — ignorado.");
                    $skipped++;
                    continue;
                }
            }

            try {
                [$chunks, $pageCount, $source] = $this->resolveChunks($file, $checksum, $chunker);
            } catch (Throwable $e) {
                $this->error("  ✗ {$filename}: {$e->getMessage()}");
                continue;
            }

            if ($chunks === []) {
                $this->warn("  ⚠ {$filename}: 0 chunks extraídos, ignorado.");
                continue;
            }

            $this->line("  → {$meta['slug']}  ({$meta['product']} / {$meta['doc_type']})  "
                . count($chunks) . " chunks, {$pageCount} páginas [{$source}]");

            if ($dryRun) {
                $this->showSample($chunks);
                continue;
            }

            try {
                $vectors = $embedder->embed(array_map(
                    fn ($c) => trim(($c['heading'] ? $c['heading'] . "\n" : '') . $c['content']),
                    $chunks
                ));
            } catch (Throwable $e) {
                $this->error("  ✗ Embeddings falharam para {$filename}: {$e->getMessage()}");
                continue;
            }

            $this->persist($meta, $filename, $checksum, $pageCount, $chunks, $vectors, $chunker);
            $ingested++;
        }

        $this->newLine();
        $this->info("Concluído. Ingeridos: {$ingested}, inalterados: {$skipped}.");

        return Command::SUCCESS;
    }

    /**
     * Get a document's chunks. Prefers the committed JSON sidecar written by
     * `mida:extract-docs` (no pdftotext needed — works on Bluehost shared
     * hosting). Falls back to live extraction only where pdftotext exists.
     *
     * @return array{0: list<array{heading: ?string, content: string}>, 1: int, 2: string}
     */
    private function resolveChunks(string $file, string $checksum, MidaDocumentChunker $chunker): array
    {
        $sidecar = dirname($file) . '/extracted/' . pathinfo($file, PATHINFO_FILENAME) . '.json';

        if (is_file($sidecar)) {
            $data = json_decode((string) file_get_contents($sidecar), true);
            if (is_array($data) && ! empty($data['chunks'])) {
                if (($data['checksum'] ?? null) !== $checksum) {
                    $this->warn('    ⚠ sidecar desatualizado vs PDF — regenere com mida:extract-docs.');
                }

                return [$data['chunks'], (int) ($data['page_count'] ?? 0), 'sidecar'];
            }
        }

        // No sidecar: extract live (requires pdftotext).
        $extracted = $chunker->extract($file);

        return [$chunker->chunk($extracted['text']), $extracted['page_count'], 'pdftotext'];
    }

    private function persist(array $meta, string $filename, string $checksum, int $pageCount, array $chunks, array $vectors, MidaDocumentChunker $chunker): void
    {
        DB::transaction(function () use ($meta, $filename, $checksum, $pageCount, $chunks, $vectors, $chunker) {
            $doc = MidaDocument::updateOrCreate(
                ['slug' => $meta['slug']],
                [
                    'title' => $meta['product'],
                    'product' => $meta['product'],
                    'doc_type' => $meta['doc_type'],
                    'version' => $meta['version'],
                    'version_date' => $meta['version_date'],
                    'filename' => $filename,
                    'checksum' => $checksum,
                    'page_count' => $pageCount,
                    'chunk_count' => count($chunks),
                    'ingested_at' => now(),
                ]
            );

            // Replace chunks wholesale — simplest correct re-ingestion.
            $doc->chunks()->delete();

            foreach ($chunks as $i => $chunk) {
                $doc->chunks()->create([
                    'chunk_index' => $i,
                    'heading' => $chunk['heading'],
                    'content' => $chunk['content'],
                    'token_estimate' => $chunker->estimateTokens($chunk['content']),
                    'embedding' => $vectors[$i] ?? null,
                ]);
            }
        });
    }

    private function showSample(array $chunks): void
    {
        foreach (array_slice($chunks, 0, 3) as $c) {
            $head = $c['heading'] ? "[{$c['heading']}] " : '';
            $this->line('      ' . $head . Str::limit(preg_replace('/\s+/', ' ', $c['content']), 120));
        }
    }

    /**
     * Parse metadata from filenames like:
     *   IPC_RSSAUDE_V9_2025_09_08.pdf
     *   CG_RS_SAUDE_V10_2025_09_08.pdf
     *   IPC_RSAP_GLOBAL_V4_31_07_2024.pdf
     *   CG_RSVH_2022_V9_16_04_2026.pdf
     *
     * @return array{slug: string, product: string, doc_type: string, version: ?string, version_date: ?\Carbon\Carbon}|null
     */
    private function parseFilename(string $filename): ?array
    {
        $name = preg_replace('/\.pdf$/i', '', $filename);
        // Normalize separators (spaces, "(1)") to underscores.
        $name = preg_replace('/\s*\(\d+\)\s*$/', '', $name);
        $name = preg_replace('/\s+/', '_', trim($name));

        if (! preg_match('/^(IPC|CG)[_-](.+?)[_-]V(\d+)(?:[_-](.+))?$/i', $name, $m)) {
            return null;
        }

        $docType = strtoupper($m[1]);
        $productCode = $m[2];
        $version = 'V' . $m[3];
        $datePart = $m[4] ?? '';

        $normalizedCode = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $productCode));
        $product = self::PRODUCT_MAP[$normalizedCode]
            ?? ('REAL ' . Str::title(str_replace('_', ' ', $productCode)));

        $slug = Str::slug(strtolower($docType . ' ' . $normalizedCode), '_');

        return [
            'slug' => $slug,
            'product' => $product,
            'doc_type' => $docType,
            'version' => $version,
            'version_date' => $this->parseDate($datePart),
        ];
    }

    /** Best-effort date parse from the trailing numeric tokens (mixed YMD / DMY). */
    private function parseDate(string $datePart): ?Carbon
    {
        if (! preg_match('/(\d{1,4})[_\-.](\d{1,2})[_\-.](\d{2,4})/', $datePart, $m)) {
            return null;
        }

        [$a, $b, $c] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        try {
            if ($m[1] >= 1000) {            // YYYY_MM_DD
                return Carbon::create($a, $b, $c)->startOfDay();
            }
            if ($c >= 1000) {               // DD_MM_YYYY
                return Carbon::create($c, $b, $a)->startOfDay();
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
