<?php

namespace App\Console\Commands;

use App\Models\ProposalDraft;
use Illuminate\Console\Command;

/**
 * LF-324 — retenção dos rascunhos da emissão (proposal_drafts).
 *
 * Decisão do André (26/10/2026): um rascunho que ninguém retoma fica 30 dias
 * desde a última gravação e depois é apagado. Leva dados de clientes (NIF,
 * respostas de saúde), por isso a lista e o retomar já ignoram os expirados;
 * esta passagem diária apaga-os de facto.
 */
class PurgeExpiredProposalDrafts extends Command
{
    protected $signature = 'proposals:purge-expired-drafts
                            {--dry-run : Mostra quantos seriam apagados, sem apagar}';

    protected $description = 'Apaga os rascunhos de propostas com mais de 30 dias sem gravação (LF-324).';

    public function handle(): int
    {
        $expired = ProposalDraft::query()->expired();

        if ($this->option('dry-run')) {
            $this->info('Rascunhos expirados: '.$expired->count());

            return self::SUCCESS;
        }

        $deleted = $expired->delete();
        $this->info("Rascunhos expirados apagados: {$deleted}");

        return self::SUCCESS;
    }
}
