<?php

namespace App\Services;

use App\Models\MarketingConsent;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use Illuminate\Support\Facades\Log;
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
    /** Dentro da transacção: log de emails, consentimentos RGPD e o marketing ligado a eles. */
    public static function deleteRowsFor(int $proposalId): void
    {
        ProposalEmailLog::where('proposal_id', $proposalId)->delete();

        $consentIds = ProposalRgpdConsent::where('proposal_id', $proposalId)->pluck('id');

        // O opt-in de marketing nascido deste processo (ligado ao processo ou
        // ao consentimento) vai com ele: ficaria um registo activo cuja única
        // origem seria uma linha que já não existe (LF-100163).
        MarketingConsent::query()
            ->where(function ($q) use ($proposalId, $consentIds) {
                $q->where(fn ($i) => $i->where('consentable_type', (new Proposal)->getMorphClass())
                    ->where('consentable_id', $proposalId));
                if ($consentIds->isNotEmpty()) {
                    $q->orWhere(fn ($i) => $i->where('consentable_type', (new ProposalRgpdConsent)->getMorphClass())
                        ->whereIn('consentable_id', $consentIds->all()));
                }
            })
            ->delete();

        ProposalRgpdConsent::where('proposal_id', $proposalId)->delete();
    }

    /** Depois do commit: a pasta do processo (já sem ficheiros), com o retorno verificado. */
    public static function deleteFolderFor(int $proposalId): void
    {
        $directory = 'proposals/' . $proposalId;
        try {
            $disk = Storage::disk('private');
            if ($disk->directoryMissing($directory)) {
                return;
            }
            if (! $disk->deleteDirectory($directory) || ! $disk->directoryMissing($directory)) {
                Log::error('Eliminar processo: a pasta do processo NÃO saiu do disco', [
                    'proposal_id' => $proposalId,
                    'directory'   => $directory,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Eliminar processo: erro a apagar a pasta do processo', [
                'proposal_id' => $proposalId,
                'error'       => $e->getMessage(),
            ]);
        }
    }
}
