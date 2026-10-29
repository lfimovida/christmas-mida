<?php

namespace App\Console\Commands;

use App\Http\Controllers\RecrutamentoController;
use App\Models\AcademyCandidate;
use App\Models\AcademyTrainee;
use App\Models\Document;
use App\Services\DocumentStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * LF-319 — retenção do currículo enviado pelo formulário público de recrutamento.
 *
 * O currículo só existe para decidir a candidatura. De quem avançou para a
 * Academia (registered, in_training, completed) fica. De quem ficou pendente
 * ou foi recusado (NOT_ADVANCED) é
 * apagado — ficheiro e linha — passados ACADEMY_CANDIDATE_CV_RETENTION_DAYS dias
 * sobre o envio (o created_at do documento). O candidato em si fica: nome e
 * contacto são outro registo (ver RgpdRetentionInventoryTest).
 */
class PurgeCandidateCvs extends Command
{
    /**
     * The `academy_candidates.status` enum is pending, registered, rejected,
     * in_training, completed. Only the first-contact states mean the candidacy
     * did not move on; registered / in_training / completed all have a trainee
     * behind them and keep their CV. The no-trainee check backs that up, so a
     * status that drifts out of step never costs an advanced candidate the CV.
     */
    public const NOT_ADVANCED = ['pending', 'rejected'];

    protected $signature = 'academy:purge-candidate-cvs {--dry-run : Mostra o que seria apagado sem apagar nada}';

    protected $description = 'Retenção do recrutamento: apaga o currículo de candidatos não inscritos ao fim da janela (LF-319).';

    public function handle(): int
    {
        $days = (int) config('academy.candidate_cv_retention_days');

        // Uma janela inválida (0, negativo, texto que o cast reduz a 0) é uma
        // configuração partida, não «apaga tudo»: não corre, e diz-o no log
        // (um comando agendado não tem ninguém a ler a consola).
        if ($days <= 0) {
            $this->error('Janela de retenção inválida (ACADEMY_CANDIDATE_CV_RETENTION_DAYS = ' . var_export($days, true) . '). Corrija a configuração — nada foi apagado.');
            Log::error('Retenção dos currículos: janela de retenção inválida — a purga não correu', [
                'ACADEMY_CANDIDATE_CV_RETENTION_DAYS' => $days,
            ]);

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subDays($days);

        $documents = Document::query()
            ->where('document_type', RecrutamentoController::CV_DOCUMENT_TYPE)
            ->whereNotNull('candidate_id')
            ->where('created_at', '<=', $cutoff)
            ->whereIn('candidate_id', AcademyCandidate::whereIn('status', PurgeCandidateCvs::NOT_ADVANCED)
                ->whereNotIn('id', AcademyTrainee::select('candidate_id'))
                ->select('id'))
            ->orderBy('id')
            ->get(['id', 'candidate_id', 'path', 'created_at']);

        if ($documents->isEmpty()) {
            $this->info("Nada a apagar: nenhum currículo de candidato não inscrito com mais de {$days} dias.");

            return self::SUCCESS;
        }

        $purged = 0;

        foreach ($documents as $document) {
            $line = sprintf('currículo #%d (candidato %d, enviado em %s)', $document->id, $document->candidate_id, $document->created_at?->format('d/m/Y') ?? '—');

            if ($dryRun) {
                $this->line("[dry-run] apagaria o {$line}");

                continue;
            }

            DocumentStorageService::deleteFile($document->path);

            // Disks do not throw on a failed delete. If the bytes are still
            // there, keep the row: it is what the next run finds them by.
            if (DocumentStorageService::diskFor($document->path) !== null) {
                Log::warning('LF-319 — currículo não apagado do disco; fica para a próxima corrida', ['document_id' => $document->id]);
                $this->warn("Não foi possível apagar o ficheiro do {$line}");

                continue;
            }

            $document->delete();
            $purged++;
            $this->line("Apagado o {$line}");
        }

        if ($dryRun) {
            $this->info("[dry-run] {$documents->count()} currículo(s) fora da janela de {$days} dias.");

            return self::SUCCESS;
        }

        Log::info('LF-319 — purga de currículos de candidatos não inscritos', [
            'retention_days' => $days,
            'purged' => $purged,
        ]);

        $this->info("{$purged} currículo(s) apagado(s) (janela de {$days} dias).");

        return self::SUCCESS;
    }
}
