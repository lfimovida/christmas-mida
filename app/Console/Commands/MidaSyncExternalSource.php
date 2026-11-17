<?php

namespace App\Console\Commands;

use App\Services\Mida\External\MidaOfficialSourceBlocked;
use App\Services\Mida\MidaExternalDocumentSyncService;
use App\Models\MidaDataSource;
use Illuminate\Console\Command;
use Throwable;

abstract class MidaSyncExternalSource extends Command
{
    protected string $sourceKey;

    public function handle(MidaExternalDocumentSyncService $sync): int
    {
        // Corre no agendador (routes/console.php): sem a Mida ligada não há
        // nada que indexar, e não se fazem pedidos à fonte nem aos embeddings.
        if (! config('services.mida.enabled')) {
            $this->warn('Mida está desativada (MIDA_ENABLED=false) — nada foi sincronizado.');

            return self::SUCCESS;
        }
        if (in_array($this->sourceKey, ['dre', 'impic'], true) && ! MidaDataSource::isEnabled($this->sourceKey)) {
            $this->warn("A fonte {$this->sourceKey} está desativada — nada foi sincronizado.");
            return self::SUCCESS;
        }

        $rawLimit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($rawLimit === false || $rawLimit < 1 || $rawLimit > 10) {
            $this->error('A opção --limit tem de ser um número inteiro entre 1 e 10.');

            return self::INVALID;
        }

        try {
            $summary = $sync->sync($this->sourceKey, $rawLimit, (bool) $this->option('dry-run'), (bool) $this->option('force'));
        } catch (MidaOfficialSourceBlocked $blocked) {
            $this->error($blocked->getMessage());
            $this->line('A Mida continua a funcionar sem esta fonte: a tool de pesquisa respetiva responde que o corpus não está carregado.');
            $this->line('Vias legítimas: pedir à instituição que autorize o nosso acesso automatizado, ou usar um feed oficial que ela publique.');

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error('Falha ao descobrir documentos oficiais: '.$exception->getMessage());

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
                ? " — {$document['chunks']} chunks, {$document['pages']} páginas"
                : ' — '.($document['error'] ?? 'erro desconhecido');
            $this->line("{$prefix}: {$document['title']}{$details}");
            $this->line('  '.$document['official_url']);
        }

        $this->newLine();
        $this->info("Concluído. Encontrados: {$summary['found']}; processados: {$summary['ingested']}; inalterados: {$summary['skipped']}; falhados: {$summary['failed']}.");

        return $summary['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
