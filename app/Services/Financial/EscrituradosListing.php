<?php

namespace App\Services\Financial;

use App\Models\Funding;
use App\Models\Proposal;
use Illuminate\Database\Eloquent\Builder;

/**
 * LF-1871 — the two lists of «Financeira › Escriturados», in ONE place so the
 * screen (FinancialEscrituradosController::index) and Mida
 * (list_escriturados) can never show different rows. Who may see them stays
 * where it was: the route's role:CEO|FinancialDirector and the controller.
 */
final class EscrituradosListing
{
    /** Credit processes at «Escriturado» with no Funding yet («por escriturar»). */
    public static function pendingQuery(): Builder
    {
        $fundingProposalIds = Funding::whereNotNull('proposal_id')->pluck('proposal_id');

        return Proposal::where('business_sector_id', 2)
            ->where('stage', 'Escriturado')
            ->whereNotIn('id', $fundingProposalIds)
            ->orderBy('created_at', 'desc');
    }

    /** Fundings already deeded, newest deed first (the monthly «pastas»). */
    public static function deededQuery(): Builder
    {
        return Funding::whereNotNull('deed_date')->orderBy('deed_date', 'desc');
    }
}
