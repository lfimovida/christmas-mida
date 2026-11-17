<?php

namespace App\Console\Commands;

use App\Services\Mida\MidaDreSyncService;
use App\Models\MidaDataSource;
use Illuminate\Console\Command;
use Throwable;

class MidaSyncDre extends Command
{
    protected $signature = 'mida:sync-dre
                            {--dry-run : Descarrega, extrai e divide sem gerar embeddings nem escrever na base de dados}
                            {--limit=50 : Número máximo de PDFs oficiais relevantes a processar (1-50)}
                            {--manifest= : Nome de um manifest histórico curado em config/mida_dre_history.php}
                            {--force : Reindexa mesmo quando o checksum e os chunks não mudaram}';

    protected $description = 'Sincroniza atos oficiais relevantes dos feeds DRE Série I e Série II/Parte E com a Mida';

    public function handle(MidaDreSyncService $sync): int
    {
        // Corre no agendador (routes/console.php): sem a Mida ligada não há
        // nada que indexar, e não se fazem pedidos ao DRE nem aos embeddings.
        if (! config('services.mida.enabled')) {
            $this->warn('Mida está desativada (MIDA_ENABLED=false) — nada foi sincronizado.');

            return self::SUCCESS;
        }
        if (! MidaDataSource::isEnabled('dre')) {
            $this->warn('A fonte DRE está desativada — nada foi sincronizado.');
            return self::SUCCESS;
        }

        $rawLimit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($rawLimit === false || $rawLimit < 1 || $rawLimit > 50) {
            $this->error('A opção --limit tem de ser um número inteiro entre 1 e 50.');

            return self::INVALID;
        }

        try {
            $manifest = trim((string) $this->option('manifest')) ?: null;
            $summary = $sync->sync(
                $rawLimit,
                (bool) $this->option('dry-run'),
                (bool) $this->option('force'),
                $manifest,
            );
        } catch (Throwable $exception) {
            $this->error('Falha ao consultar o feed do DRE: '.$exception->getMessage());

            return self::FAILURE;
        }

        foreach ($summary['documents'] as $document) {
            $prefix = match ($document['status']) {
                'ingested' => '✓ ingerido',
                'dry-run' => '→ simulado',
                'skipped' => '• inalterado',
                default => '✗ falhou',
            };
            $details = isset($document['chunks'])
                ? " — {$document['chunks']} chunks, {$document['pages']} páginas, {$document['bytes']} bytes"
                : ' — '.($document['error'] ?? 'erro desconhecido');
            $this->line("{$prefix}: {$document['title']}{$details}");
            if (isset($document['series'])) {
                $part = $document['part'] ? ", Parte {$document['part']}" : '';
                $origin = $document['origin_institution'] ? " — origem: {$document['origin_institution']}" : '';
                $this->line("  DRE Série {$document['series']}{$part} — {$document['document_type']} — {$document['representation_type']}{$origin}");
            }
            $this->line('  '.$document['official_url']);
        }

        $this->newLine();
        $this->info("Concluído. Encontrados: {$summary['found']}; processados: {$summary['ingested']}; inalterados: {$summary['skipped']}; falhados: {$summary['failed']}.");

        return $summary['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
