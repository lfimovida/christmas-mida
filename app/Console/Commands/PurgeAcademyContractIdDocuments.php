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
        $days = $service->idDocumentRetentionDays();
        $dryRun = (bool) $this->option('dry-run');

        $contracts = $service->contractsWithExpiredIdDocument()->get();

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

            if ($service->purgeIdDocument($contract, AcademyConsultantContract::PURGE_EXPIRED)) {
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
}
