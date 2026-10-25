<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * LF-100376 — limpeza dos ficheiros temporários dos assistentes de criação.
 *
 * Os assistentes de criação de proposta (crédito e seguro) gravam o CC dos
 * titulares e o «Documento Importante» no disco `local`, em temp/…, e guardam
 * só o caminho na sessão (CCDocumentController). A emissão copia-os para o
 * processo e apaga-os; um assistente abandonado — separador fechado, sessão
 * expirada, «nova proposta» por cima (session()->forget('proposal')) — deixava
 * o CC do cliente no disco para sempre, sem nada que o referisse: não há linha
 * na base de dados, e por isso a retirada de consentimento também não o via.
 *
 * Apaga os ficheiros com mais de 24 h (ou mais do que a duração da sessão, se
 * for maior: o caminho só vive na sessão, e uma sessão viva ainda o pode usar).
 * O caminho também fica no rascunho do browser; o restoreDraft e a emissão só
 * contam uma entrada cujo ficheiro ainda existe (App\Support\WizardTempUpload),
 * por isso um rascunho de há dias volta a pedir o CC em vez de emitir sem ele.
 * Também os soltos em temp/ (mapa e simulação do relatório ao cliente, zips
 * de recibos), que o próprio pedido apaga — salvo se ele morrer a meio.
 */
class PurgeAbandonedWizardUploads extends Command
{
    /** Pastas do disco `local` com ficheiros que só uma sessão referencia. */
    public const DIRECTORIES = ['temp/identity-documents', 'temp/important-documents'];

    /** Os ficheiros soltos em temp/ (sem subpastas). */
    public const LOOSE_DIRECTORY = 'temp';

    public const ABANDON_AFTER_HOURS = 24;

    protected $signature = 'proposals:purge-abandoned-uploads
                            {--dry-run : Mostra quantos seriam apagados, sem apagar}';

    protected $description = 'Apaga os ficheiros temporários (CC, documento importante) de assistentes de criação abandonados.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $disk = Storage::disk('local');

        $minutes = max(self::ABANDON_AFTER_HOURS * 60, (int) config('session.lifetime', 0));
        $cutoff = now()->subMinutes($minutes)->getTimestamp();

        $files = $disk->files(self::LOOSE_DIRECTORY);
        foreach (self::DIRECTORIES as $directory) {
            $files = array_merge($files, $disk->allFiles($directory));
        }

        $purged = 0;
        $failed = 0;
        foreach ($files as $path) {
            // .gitignore e afins não são uploads.
            if (str_starts_with(basename($path), '.')) {
                continue;
            }
            try {
                if ($disk->lastModified($path) >= $cutoff) {
                    continue;
                }
            } catch (\Throwable) {
                // Apagado entretanto (a emissão terminou): nada a fazer.
                continue;
            }
            if ($dryRun) {
                $purged++;

                continue;
            }
            // O disco não lança num delete falhado: o retorno é a verdade.
            if ($disk->delete($path)) {
                $purged++;
            } else {
                $failed++;
            }
        }

        $verb = $dryRun ? 'would purge' : 'purged';
        // Só contagens, como no fines:purge-abandoned.
        Log::info("proposals:purge-abandoned-uploads {$verb} {$purged} abandoned wizard uploads", [
            'failed' => $failed,
            'older_than_minutes' => $minutes,
        ]);
        if ($failed > 0) {
            Log::error('proposals:purge-abandoned-uploads: ficheiros temporários de clientes NÃO saíram do disco', ['failed' => $failed]);
        }
        $this->info("{$verb}: {$purged}; failed: {$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
