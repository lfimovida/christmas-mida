<?php

namespace App\Console\Commands;

use App\Models\AcademyConsultantContract;
use App\Services\Academy\AcademyConsultantContractService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * LF-100185 — retenção da cópia do BI/CC entregue com o contrato de consultor.
 *
 * O documento de identificação só existe para conferir a assinatura. Quando a
 * Academia decide (validar ou rejeitar), o ficheiro é apagado nesse momento
 * pelo AcademyConsultantContractService. Este comando é a rede para o resto:
 * entregas que ninguém decidiu e que ficariam com o BI no disco para sempre.
 *
 * Janela: config('academy.contract_id_document_retention_days') dias contados a
 * partir da entrega (submitted_at). O contrato assinado NÃO é tocado.
 */
class PurgeAcademyContractIdDocuments extends Command
{
    protected $signature = 'academy:purge-contract-id-documents {--dry-run : Mostra o que seria apagado sem apagar nada}';

    protected $description = 'Apaga a cópia do BI/CC de contratos de consultor entregues há mais de N dias e nunca decididos (LF-100185).';

    public function handle(AcademyConsultantContractService $service): int
    {
        // Uma janela inválida (ACADEMY_CONTRACT_ID_RETENTION_DAYS a 0, negativo,
        // ou texto que o cast a int reduz a 0 — "noventa", "n/a", vazio) NÃO pode
        // significar "corre na mesma com os 30 dias do defeito": quem pediu 90
        // ficaria com uma purga três vezes mais agressiva do que julga ter
        // configurado, sem um único aviso, e a apagar documentos de identificação.
        // O comando recusa-se a correr e não apaga nada.
        $configured = (int) config('academy.contract_id_document_retention_days', 30);

        if ($configured <= 0) {
            $this->error(
                'Janela de retenção inválida (ACADEMY_CONTRACT_ID_RETENTION_DAYS = '
                . var_export(config('academy.contract_id_document_retention_days'), true)
                . '). Corrija a configuração — nada foi apagado.'
            );

            return self::FAILURE;
        }

        $days = $service->idDocumentRetentionDays();
        $dryRun = (bool) $this->option('dry-run');

        // The trainee's status decides the purge reason (reasonFor) — load it up
        // front: lazy loading is disabled outside production.
        $contracts = $service->contractsWithExpiredIdDocument()->with('trainee:id,status')->get();

        if ($contracts->isEmpty()) {
            $this->info("Nada a apagar: nenhuma cópia do BI/CC com mais de {$days} dias sem decisão.");

            return self::SUCCESS;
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

            return self::SUCCESS;
        }

        Log::info('LF-100185 — purga de cópias do BI/CC da Academia', [
            'retention_days' => $days,
            'purged' => $purged,
        ]);

        $this->info("{$purged} cópia(s) do BI/CC apagada(s) (janela de {$days} dias).");

        return self::SUCCESS;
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
