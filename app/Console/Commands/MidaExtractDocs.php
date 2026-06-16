<?php

namespace App\Console\Commands;

use App\Services\Mida\MidaDocumentChunker;
use Illuminate\Console\Command;
use Throwable;

/**
 * Authoring step for Mida's product-docs knowledge base: extracts + chunks each
 * PDF and writes a committed JSON sidecar (resources/mida-docs/extracted/<name>.json).
 *
 * This is the ONLY step that needs `pdftotext` (poppler-utils). It is run locally
 * by a developer when adding/updating documents; the resulting sidecars are
 * committed so that `mida:ingest-docs` can run on any environment — including
 * Bluehost shared hosting, which has no pdftotext — without it.
 *
 *   php artisan mida:extract-docs          # regenerate all sidecars
 */
class MidaExtractDocs extends Command
{
    protected $signature = 'mida:extract-docs
                            {path? : Directory of PDFs (default: resources/mida-docs)}';

    protected $description = 'Extract + chunk RVS PDFs into committed JSON sidecars (requires pdftotext)';

    public function handle(MidaDocumentChunker $chunker): int
    {
        $path = rtrim($this->argument('path') ?: base_path('resources/mida-docs'), '/');
        if (! is_dir($path)) {
            $this->error("Diretório não encontrado: {$path}");

            return Command::FAILURE;
        }

        $outDir = $path . '/extracted';
        if (! is_dir($outDir) && ! mkdir($outDir, 0755, true) && ! is_dir($outDir)) {
            $this->error("Não foi possível criar {$outDir}");

            return Command::FAILURE;
        }

        $files = collect(glob($path . '/*.pdf'))->sort()->values();
        if ($files->isEmpty()) {
            $this->warn("Sem PDFs em {$path}.");

            return Command::SUCCESS;
        }

        $written = 0;
        foreach ($files as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            try {
                $extracted = $chunker->extract($file);
                $chunks = $chunker->chunk($extracted['text']);
            } catch (Throwable $e) {
                $this->error("  ✗ {$name}: {$e->getMessage()}");

                continue;
            }

            if ($chunks === []) {
                $this->warn("  ⚠ {$name}: 0 chunks, ignorado.");

                continue;
            }

            $payload = [
                'checksum' => hash_file('sha256', $file),
                'page_count' => $extracted['page_count'],
                'chunks' => $chunks,
            ];

            file_put_contents(
                "{$outDir}/{$name}.json",
                json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
            );
            $this->line('  ✓ ' . $name . '.json  (' . count($chunks) . ' chunks)');
            $written++;
        }

        $this->info("Sidecars escritos: {$written} em {$outDir}.");

        return Command::SUCCESS;
    }
}
