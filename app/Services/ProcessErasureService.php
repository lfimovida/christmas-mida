<?php

namespace App\Services;

use App\Http\Controllers\ProcessManagementController;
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
        // LF-1560: the portal robot's audit (holder id + sha256 of their tax documents).
        'portal_robot_runs',
        // LF-1560 slice 2: the streamed login sessions (holder id, portal, consent).
        'portal_robot_sessions',
    ];

    /**
     * Dentro da transacção, ANTES de $proposal->delete(): os ids a apagar e os
     * caminhos das FINEs antigas. Com as FKs ligadas (InnoDB), o delete do
     * processo anula `proposal_rgpd_consents.proposal_id` (nullOnDelete) e apaga
     * em cascata `fine_extractions`, por isso um `where proposal_id = X` feito
     * depois já não encontra nada; com elas desligadas (MyISAM em dev/prod) nada
     * muda. Recolher antes e apagar por id depois é correcto nos dois casos.
     *
     * Consentimentos RGPD: só os sem `rejected_at`. Os que têm são a PROVA do
     * Art. 7 (já anonimizados pela retirada: IPs, token) e ficam de propósito.
     * FINEs `fine/{hash}.pdf` (11/08 a 23/08): a linha é o único ponteiro, por
     * isso o caminho é lido aqui e o ficheiro apagado depois do commit.
     *
     * @return array{rows: array<string, list<int>>, consent_ids: list<int>, fine_paths: list<string>}
     */
    public static function collectFor(int $proposalId): array
    {
        // Do not delete discovery/consent evidence while a withdrawal is incomplete.
        RgpdConsentWithdrawalService::reconcileWithdrawal($proposalId);
        $proposal = \App\Models\Proposal::findOrFail($proposalId);
        $midaToken = app(\App\Services\Mida\MidaFragmentStore::class)->beginErasure($proposal);
        $rows = [];
        foreach (self::TABLES_BY_PROPOSAL_ID as $table) {
            if (Schema::hasTable($table)) {
                $rows[$table] = DB::table($table)->where('proposal_id', $proposalId)->pluck('id')->all();
            }
        }

        // Os sinos da equipa sobre o processo (LF-100516): `notifications` não tem
        // proposal_id, aponta pelo JSON — o mesmo par que o
        // deleteStaffNotifications() da retirada apaga. Sem isto ficavam na lista
        // de notificações, depois do processo, com o número e o nome do cliente.
        $rows['notifications'] = DB::table('notifications')
            ->where(function ($q) use ($proposalId) {
                $q->where('data->related_model_type', \App\Models\Proposal::class)
                  ->where('data->related_model_id', $proposalId);
            })
            ->orWhere('data->data->proposal_id', $proposalId)
            ->pluck('id')
            ->all();

        return [
            'mida' => ['proposal_id' => $proposalId, 'token' => $midaToken],
            'rows' => $rows,
            'consent_ids' => ProposalRgpdConsent::where('proposal_id', $proposalId)
                ->whereNull('rejected_at')
                ->pluck('id')
                ->all(),
            'fine_paths' => ProcessManagementController::fineFilePathsOutsideDirectory($proposalId),
        ];
    }

    /**
     * Dentro da transacção, DEPOIS de $proposal->delete(), com o que collectFor()
     * recolheu: em MyISAM estas tabelas não entram no rollback, por isso
     * apagá-las por último estreita a janela em que um erro repõe o processo mas
     * já não os seus dados. Apaga por id, nunca por proposal_id (ver collectFor).
     *
     * Marketing: só o `credit_process` ligado aos consentimentos apagados; o do
     * formulário público antigo (`financing`) é outra base legal e fica.
     */
    public static function deleteRowsFor(array $collected): void
    {
        foreach ($collected['rows'] as $table => $ids) {
            if ($table === 'mida_message_proposals') {
                // Discovery survives until the durable post-commit cleanup has completed.
                continue;
            }
            foreach (array_chunk($ids, 500) as $chunk) {
                DB::table($table)->whereIn('id', $chunk)->delete();
            }
        }

        $consentIds = $collected['consent_ids'];
        if ($consentIds !== []) {
            $creditRows = MarketingConsent::query()
                ->where('source', MarketingConsent::SOURCE_CREDIT_PROCESS)
                ->where('consentable_type', (new ProposalRgpdConsent)->getMorphClass())
                ->whereIn('consentable_id', $consentIds);
            $affectedEmails = (clone $creditRows)->pluck('email')->all();
            $creditRows->delete();

            // LF-1648 — o consentimento apagado podia estar a dispensar o email
            // de confirmação de um pedido posterior do mesmo endereço. Só depois
            // do commit: com um rollback não sai email por um apagamento que não
            // aconteceu (nem fica o SMTP a correr com as linhas bloqueadas).
            // Só no apagamento do processo, não na retirada RGPD: aí o email
            // pode ser um endereço antigo da pessoa que acabou de retirar.
            DB::afterCommit(fn () => MarketingConsent::sendHeldConfirmations($affectedEmails));

            ProposalRgpdConsent::whereIn('id', $consentIds)->delete();
        }
    }

    /**
     * Depois do commit: FINEs (a pasta e os ficheiros antigos recolhidos antes de
     * as linhas saírem) e as pastas do processo, nos dois discos, com o retorno
     * verificado.
     */
    public static function deleteFolderFor(int $proposalId, array $collected): void
    {
        ProcessManagementController::purgeFines($proposalId, $collected['fine_paths']);

        // LF-1661: o Cartão de Cidadão enviado no chat da Mida e ligado a um
        // titular deste processo (ficheiro e texto; um delete recusado fica para
        // o mida:purge-attachments, sem nome nem texto).
        if (Schema::hasTable('mida_attachments')) {
            \App\Services\Mida\Attachments\MidaAttachmentStore::purgeForProposal($proposalId);
        }

        foreach (['private', 'public'] as $diskName) {
            foreach (['proposals', 'bank-attachments', 'client-report-insurance'] as $root) {
                self::deleteDirectory($diskName, $root.'/'.$proposalId, $proposalId);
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
                    'disk' => $diskName,
                    'directory' => $directory,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Eliminar processo: erro a apagar a pasta do processo', [
                'proposal_id' => $proposalId,
                'disk' => $diskName,
                'error_class' => $e::class,
            ]);
        }
    }
}
