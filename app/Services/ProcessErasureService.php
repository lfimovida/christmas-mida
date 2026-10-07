<?php

namespace App\Services;

use App\Models\MarketingConsent;
use App\Models\ProposalRgpdConsent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * O que «Eliminar Processo» (crédito) apaga para além do processo em si
 * (LF-100163, LF-100405). Estas tabelas não têm chave estrangeira que apague
 * (proposal_email_logs: cascadeOnDelete, que não faz nada nas tabelas MyISAM;
 * proposal_rgpd_consents: nullOnDelete, que deixa a linha com os dados do
 * cliente e sem processo), por isso apaga-se explicitamente, na mesma
 * transacção que o processo. Partilhado pelos dois caminhos de eliminação.
 */
class ProcessErasureService
{
    /**
     * Tabelas sem FK que apague (MyISAM) com linhas do processo, a apagar em
     * código (LF-100405). Fora de propósito: `leads` (registo da própria pessoa)
     * e `support_tickets` (da equipa), que a FK deixa com proposal_id a NULL.
     */
    public const TABLES_BY_PROPOSAL_ID = [
        'proposal_email_logs',
        'bank_fines',
        'fine_extractions',
        'proposal_client_reports',
        'proposal_bank_managers',
        'mida_message_proposals',
        'proposal_bank_responses',
        'bank_send_drafts',
        'scheduled_bank_sends',
    ];

    /**
     * Dentro da transacção, DEPOIS de $proposal->delete(): em MyISAM estas
     * tabelas não entram no rollback, por isso apagá-las por último estreita a
     * janela em que um erro repõe o processo mas já não os seus dados.
     *
     * Consentimentos RGPD: só os sem `rejected_at`. Os que têm são a PROVA do
     * Art. 7 (já anonimizados pela retirada: IPs, token) e ficam de propósito.
     * Marketing: só o `credit_process` ligado a esses consentimentos; o do
     * formulário público antigo (`financing`) é outra base legal e fica.
     */
    public static function deleteRowsFor(int $proposalId): void
    {
        foreach (self::TABLES_BY_PROPOSAL_ID as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('proposal_id', $proposalId)->delete();
            }
        }

        $consentIds = ProposalRgpdConsent::where('proposal_id', $proposalId)
            ->whereNull('rejected_at')
            ->pluck('id');

        if ($consentIds->isNotEmpty()) {
            MarketingConsent::query()
                ->where('source', MarketingConsent::SOURCE_CREDIT_PROCESS)
                ->where('consentable_type', (new ProposalRgpdConsent)->getMorphClass())
                ->whereIn('consentable_id', $consentIds->all())
                ->delete();

            ProposalRgpdConsent::whereIn('id', $consentIds->all())->delete();
        }
    }

    /** Depois do commit: FINEs e pastas do processo, nos dois discos, com o retorno verificado. */
    public static function deleteFolderFor(int $proposalId): void
    {
        \App\Http\Controllers\ProcessManagementController::purgeFines($proposalId);

        foreach (['private', 'public'] as $diskName) {
            foreach (['proposals', 'bank-attachments', 'client-report-insurance'] as $root) {
                self::deleteDirectory($diskName, $root . '/' . $proposalId, $proposalId);
            }
        }
    }

    private static function deleteDirectory(string $diskName, string $directory, int $proposalId): void
    {
        try {
            $disk = Storage::disk($diskName);
            if ($disk->directoryMissing($directory)) {
                return;
            }
            if (! $disk->deleteDirectory($directory) || ! $disk->directoryMissing($directory)) {
                Log::error('Eliminar processo: a pasta do processo NÃO saiu do disco', [
                    'proposal_id' => $proposalId,
                    'disk'        => $diskName,
                    'directory'   => $directory,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Eliminar processo: erro a apagar a pasta do processo', [
                'proposal_id' => $proposalId,
                'disk'        => $diskName,
                'error'       => $e->getMessage(),
            ]);
        }
    }
}
