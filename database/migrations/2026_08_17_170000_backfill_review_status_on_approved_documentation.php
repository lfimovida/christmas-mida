<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Until the validation cycle was unified, approving the documentation and
 * validating each document were two unrelated actions: the "Aprovar" button set
 * docs_approved_at and moved the stage, while review_status stayed untouched.
 * Every proposal approved that way still lists its documents as "Por validar",
 * which contradicts the process state the same page shows.
 *
 * The credit team did approve that documentation, on that date — there was just
 * nowhere to record it per file. This writes that verdict down.
 *
 * Scope: only what the validation panel covers (submitted slot uploads and the
 * identity Cartão de Cidadão), and only files that already existed when the
 * approval happened — anything attached afterwards was never part of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $proposals = DB::table('proposals')
            ->whereNotNull('docs_approved_at')
            ->get(['id', 'docs_approved_at']);

        $touched = 0;

        foreach ($proposals as $proposal) {
            $holderIds = DB::table('account_holders')
                ->whereIn('funding_proposal_id', function ($q) use ($proposal) {
                    $q->select('id')->from('funding_proposals')->where('proposal_id', $proposal->id);
                })
                ->pluck('id');

            // Whoever closed the validation, taken from the history row reject()/
            // approve() writes. Null when the record predates it.
            $approverId = DB::table('proposal_status_histories')
                ->where('proposal_id', $proposal->id)
                ->where('description', 'like', 'Documentação aprovada%')
                ->orderByDesc('created_at')
                ->value('user_id');

            $touched += DB::table('documents')
                ->whereNull('purged_at')
                ->where(fn ($q) => $q->whereNull('review_status')->orWhere('review_status', 'pending'))
                ->where('created_at', '<=', $proposal->docs_approved_at)
                ->where(function ($q) use ($proposal, $holderIds) {
                    $q->where(fn ($slot) => $slot->where('proposal_id', $proposal->id)
                            ->whereNotNull('funding_required_document_id')
                            ->whereNotNull('submitted_at'))
                      ->orWhere(fn ($identity) => $identity->whereIn('account_holder_id', $holderIds)
                            ->where('document_type', 'cc')
                            ->where('is_sensitive', true));
                })
                ->update([
                    'review_status' => 'approved',
                    'reviewed_at'   => $proposal->docs_approved_at,
                    'reviewed_by'   => $approverId,
                    'updated_at'    => now(),
                ]);
        }

        echo "Backfill: {$touched} documento(s) marcados como aprovados em {$proposals->count()} processo(s).\n";
    }

    /**
     * Reverts only the rows this migration could have written — approved with a
     * reviewed_at exactly equal to the proposal's approval timestamp. A document
     * genuinely approved at that same second would be reverted too; it is the
     * closest a backfill of this kind can get to reversible.
     */
    public function down(): void
    {
        $proposals = DB::table('proposals')
            ->whereNotNull('docs_approved_at')
            ->get(['id', 'docs_approved_at']);

        foreach ($proposals as $proposal) {
            $holderIds = DB::table('account_holders')
                ->whereIn('funding_proposal_id', function ($q) use ($proposal) {
                    $q->select('id')->from('funding_proposals')->where('proposal_id', $proposal->id);
                })
                ->pluck('id');

            DB::table('documents')
                ->where('review_status', 'approved')
                ->where('reviewed_at', $proposal->docs_approved_at)
                ->where(function ($q) use ($proposal, $holderIds) {
                    $q->where('proposal_id', $proposal->id)
                      ->orWhereIn('account_holder_id', $holderIds);
                })
                ->update([
                    'review_status' => 'pending',
                    'reviewed_at'   => null,
                    'reviewed_by'   => null,
                    'updated_at'    => now(),
                ]);
        }
    }
};
