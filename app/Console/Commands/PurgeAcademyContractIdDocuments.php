<?php

namespace App\Console\Commands;

use App\Models\AcademyConsultantContract;
use App\Services\Academy\AcademyConsultantContractService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Retenção dos ficheiros do contrato de consultor da Academia.
 *
 *  - LF-100185, cópia do BI/CC: só existe para conferir a assinatura. Quando a
 *    Academia decide (validar ou rejeitar), o ficheiro é apagado nesse momento
 *    pelo AcademyConsultantContractService. Esta varredura é a rede para o
 *    resto: entregas que ninguém decidiu e que ficariam com o BI no disco para
 *    sempre. Janela contada a partir da entrega (submitted_at).
 *
 *  - LF-1159, contrato de quem nunca foi convertido: a minuta e o PDF assinado
 *    guardam nome, NIF, CC, morada e IBAN. De um consultor têm finalidade
 *    contratual e ficam; de quem nunca chegou a consultor, não. Janela contada
 *    a partir da última coisa que aconteceu no contrato.
 *
 * O contrato de quem FOI convertido nunca é tocado por nenhuma das duas.
 */
class PurgeAcademyContractIdDocuments extends Command
{
    protected $signature = 'academy:purge-contract-id-documents {--dry-run : Mostra o que seria apagado sem apagar nada}';

    protected $description = 'Retenção da Academia: apaga a cópia do BI/CC de entregas nunca decididas (LF-100185) e o contrato de quem nunca foi convertido (LF-1159).';

    public function handle(AcademyConsultantContractService $service): int
    {
        // Uma janela inválida (env a 0, negativo, ou texto que o cast a int
        // reduz a 0 — "noventa", "n/a", vazio) NÃO pode significar "corre na
        // mesma com o defeito": quem pediu 90 ficaria com uma purga três vezes
        // mais agressiva do que julga ter configurado, sem um único aviso, e a
        // apagar documentos de identificação. O comando recusa-se a correr e não
        // apaga nada — nem numa varredura nem na outra, por isso as duas janelas
        // são validadas ANTES de qualquer apagamento.
        $windows = [
            'academy.contract_id_document_retention_days' => 'ACADEMY_CONTRACT_ID_RETENTION_DAYS',
            'academy.unconverted_contract_retention_days' => 'ACADEMY_UNCONVERTED_CONTRACT_RETENTION_DAYS',
        ];

        foreach ($windows as $key => $env) {
            if ((int) config($key) <= 0) {
                $this->error(
                    "Janela de retenção inválida ({$env} = " . var_export(config($key), true)
                    . '). Corrija a configuração — nada foi apagado.'
                );

                return self::FAILURE;
            }
        }

        // A ORDEM entre as duas janelas também é condição para correr, não uma
        // convenção da configuração por defeito. Quando o BI/CC expira sem
        // decisão, a entrega fica viva à espera de uma nova — o que exige que o
        // CONTRATO ainda esteja no disco. Com a janela do contrato igual ou
        // menor, a mesma corrida (ou uma anterior) apagava o contrato de uma
        // entrega ainda por decidir. Validado aqui, e não num teste que compara
        // os dois números do config/academy.php entre si: um env mal posto
        // chega a produção sem passar por teste nenhum.
        $idDays = (int) config('academy.contract_id_document_retention_days');
        $contractDays = (int) config('academy.unconverted_contract_retention_days');

        if ($contractDays <= $idDays) {
            $this->error(
                "A janela do contrato (ACADEMY_UNCONVERTED_CONTRACT_RETENTION_DAYS = {$contractDays}) tem de ser maior do que a do BI/CC "
                . "(ACADEMY_CONTRACT_ID_RETENTION_DAYS = {$idDays}): senão o contrato de uma entrega ainda por decidir é apagado. "
                . 'Corrija a configuração — nada foi apagado.'
            );

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $this->purgeIdDocuments($service, $dryRun);
        $this->purgeUnconvertedContracts($service, $dryRun);

        return self::SUCCESS;
    }

    /** LF-100185 — a cópia do BI/CC de entregas que ninguém decidiu. */
    private function purgeIdDocuments(AcademyConsultantContractService $service, bool $dryRun): void
    {
        $days = $service->idDocumentRetentionDays();

        // The trainee's status decides the purge reason (reasonFor) — load it up
        // front: lazy loading is disabled outside production.
        $contracts = $service->contractsWithExpiredIdDocument()->with('trainee:id,status')->get();

        if ($contracts->isEmpty()) {
            $this->info("Nada a apagar: nenhuma cópia do BI/CC com mais de {$days} dias sem decisão.");

            return;
        }

        $purged = 0;

        foreach ($contracts as $contract) {
            $line = sprintf(
                'contrato #%d (formando %d, estado %s, entregue em %s)',
                $contract->id,
                $contract->trainee_id,
                $contract->status,
                $contract->submitted_at?->format('d/m/Y') ?? '—'
            );

            if ($dryRun) {
                $this->line("[dry-run] apagaria o BI/CC do {$line}");

                continue;
            }

            if ($service->purgeIdDocument($contract, $this->reasonFor($contract))) {
                $purged++;
                $this->line("BI/CC apagado do {$line}");
            }
        }

        if ($dryRun) {
            $this->info("[dry-run] {$contracts->count()} cópia(s) do BI/CC fora da janela de {$days} dias.");

            return;
        }

        Log::info('LF-100185 — purga de cópias do BI/CC da Academia', [
            'retention_days' => $days,
            'purged' => $purged,
        ]);

        $this->info("{$purged} cópia(s) do BI/CC apagada(s) (janela de {$days} dias).");
    }

    /** LF-1159 — a minuta e o contrato assinado de quem nunca foi convertido. */
    private function purgeUnconvertedContracts(AcademyConsultantContractService $service, bool $dryRun): void
    {
        $days = $service->unconvertedContractRetentionDays();

        $contracts = $service->contractsWithExpiredUnconvertedContract()->with('trainee:id,status')->get();

        if ($contracts->isEmpty()) {
            $this->info("Nada a apagar: nenhum contrato por converter com mais de {$days} dias.");

            return;
        }

        $purged = 0;

        foreach ($contracts as $contract) {
            $line = sprintf(
                'contrato #%d (formando %d, estado %s, última ação em %s)',
                $contract->id,
                $contract->trainee_id,
                $contract->status,
                ($contract->rejected_at ?? $contract->submitted_at ?? $contract->generated_at)?->format('d/m/Y') ?? '—'
            );

            if ($dryRun) {
                $this->line("[dry-run] apagaria os ficheiros do {$line}");

                continue;
            }

            if ($service->purgeContractFiles($contract, AcademyConsultantContract::PURGE_UNCONVERTED)) {
                $purged++;
                $this->line("Contrato apagado do disco: {$line}");
            }
        }

        if ($dryRun) {
            $this->info("[dry-run] {$contracts->count()} contrato(s) por converter fora da janela de {$days} dias.");

            return;
        }

        Log::info('LF-1159 — purga de contratos de formandos não convertidos', [
            'retention_days' => $days,
            'purged' => $purged,
        ]);

        $this->info("{$purged} contrato(s) apagado(s) do disco (janela de {$days} dias).");
    }

    /**
     * A contract only reaches this sweep already decided (or already converted)
     * when its immediate purge failed on disk. It keeps the reason of what really
     * happened, so nobody is told the window closed "sem decisão".
     */
    private function reasonFor(AcademyConsultantContract $contract): string
    {
        return match (true) {
            $contract->status === AcademyConsultantContract::STATUS_VALIDATED => AcademyConsultantContract::PURGE_VALIDATED,
            $contract->status === AcademyConsultantContract::STATUS_REJECTED => AcademyConsultantContract::PURGE_REJECTED,
            $contract->trainee?->status === 'completed' => AcademyConsultantContract::PURGE_CONVERTED,
            default => AcademyConsultantContract::PURGE_EXPIRED,
        };
    }
}
