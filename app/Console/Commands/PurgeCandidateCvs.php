<?php

namespace App\Console\Commands;

use App\Models\AcademyCandidate;
use App\Models\AcademyTrainee;
use App\Models\CandidateNote;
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
 *
 * LF-100803 — passa a valer para TODOS os documentos do candidato (cópia do
 * CC frente/verso, certidões, currículo…), não só o currículo: antes, o CC de
 * um candidato recusado ficava no disco para sempre. Mesma regra, mesma
 * janela, mesmas guardas; o nome do comando fica (é o que o agendamento
 * chama). A janela conta do envio do documento: não existe data da mudança
 * de estado do candidato, por isso o candidato também tem de estar parado a
 * janela inteira (sem edição nem nota). Candidatos convertidos (com formando) ficam como
 * hoje — pergunta 1 do LF-100803.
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

    /**
     * LF-100803 (review t41 of #1128) — a document that also hangs off another
     * record (a proposal, a holder, a trainee, a house, a real-estate process)
     * is that record's too: never purged here, whatever its candidate_id says.
     */
    public const OTHER_PARENTS = [
        'proposal_id', 'account_holder_id', 'policyholder_id', 'insured_person_id',
        'trainee_id', 'house_id', 'real_estate_process_id',
        // Reviews t41/t43 of #1128: the other owner FKs on documents (the
        // documents library treats them as owners too).
        'commission_id', 'salary_payment_id', 'funding_required_document_id', 'property_required_document_id',
    ];

    protected $signature = 'academy:purge-candidate-cvs {--dry-run : Mostra o que seria apagado sem apagar nada}';

    protected $description = 'Retenção do recrutamento: apaga os documentos (CC, certidões, currículo) de candidatos não inscritos ao fim da janela (LF-319, LF-100803).';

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

        // LF-100803 (review t41 of #1128) — «pending» is every active funnel
        // stage (novo, entrevista, documentacao, pronto): a candidate still in
        // «documentação» would lose the CC they just sent. The window therefore
        // also needs the CANDIDATE idle for the whole window: not edited
        // (updated_at, which a stage move or a rejection sets) and no note
        // (every stage move writes one). A rejected candidate's window thus
        // runs from the rejection, not from the upload. (whereNotNull in the
        // NOT IN subqueries: one NULL there would make NOT IN match nothing.)
        $documents = Document::query()
            ->whereNotNull('candidate_id')
            ->where('created_at', '<=', $cutoff)
            ->where(function ($q) {
                foreach (self::OTHER_PARENTS as $column) {
                    $q->whereNull($column);
                }
            })
            ->whereIn('candidate_id', AcademyCandidate::whereIn('status', PurgeCandidateCvs::NOT_ADVANCED)
                ->whereNotIn('id', AcademyTrainee::whereNotNull('candidate_id')->select('candidate_id'))
                ->where(fn ($q) => $q->whereNull('updated_at')->orWhere('updated_at', '<=', $cutoff))
                ->whereNotIn('id', CandidateNote::whereNotNull('candidate_id')->where('created_at', '>', $cutoff)->select('candidate_id'))
                ->select('id'))
            ->orderBy('id')
            ->get(['id', 'candidate_id', 'document_type', 'path', 'created_at']);

        if ($documents->isEmpty()) {
            $this->info("Nada a apagar: nenhum documento de candidato não inscrito com mais de {$days} dias.");

            return self::SUCCESS;
        }

        $purged = 0;

        foreach ($documents as $document) {
            // Só ids e o tipo do documento: nunca o nome do candidato nem o do ficheiro.
            $line = sprintf('documento #%d (%s, candidato %d, enviado em %s)', $document->id, $document->document_type ?? 'sem tipo', $document->candidate_id, $document->created_at?->format('d/m/Y') ?? '—');

            if ($dryRun) {
                $this->line("[dry-run] apagaria o {$line}");

                continue;
            }

            DocumentStorageService::deleteFile($document->path, ['document_id' => $document->id]);

            // Disks do not throw on a failed delete. If the bytes are still
            // there, keep the row: it is what the next run finds them by.
            if (DocumentStorageService::diskFor($document->path) !== null) {
                Log::warning('LF-100803 — documento de candidato não apagado do disco; fica para a próxima corrida', ['document_id' => $document->id]);
                $this->warn("Não foi possível apagar o ficheiro do {$line}");

                continue;
            }

            $document->delete();
            $purged++;
            $this->line("Apagado o {$line}");
        }

        if ($dryRun) {
            $this->info("[dry-run] {$documents->count()} documento(s) de candidatos fora da janela de {$days} dias.");

            return self::SUCCESS;
        }

        Log::info('LF-100803 — purga de documentos de candidatos não inscritos', [
            'retention_days' => $days,
            'purged' => $purged,
        ]);

        $this->info("{$purged} documento(s) de candidatos apagado(s) (janela de {$days} dias).");

        return self::SUCCESS;
    }
}
