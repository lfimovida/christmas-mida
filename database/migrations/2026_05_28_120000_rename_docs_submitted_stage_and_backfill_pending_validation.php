<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Renames the misleading "Documentos Submetidos" stage to "Documentos
     * Aprovados" (the value is only ever set after staff approval) and
     * backfills proposals that were waiting in "Documentos requisitados" with
     * docs_submitted_at already set — those become the new explicit
     * "Documentos em validação" intermediate stage.
     */
    public function up(): void
    {
        // (a) Rename: every proposal currently at "Documentos Submetidos" or
        //     beyond has, by definition, been approved (see backfill in
        //     2026_05_22_160000_add_docs_approval_to_proposals_table.php) — so
        //     the rename is purely cosmetic.
        DB::table('proposals')
            ->where('stage', 'Documentos Submetidos')
            ->update(['stage' => 'Documentos Aprovados']);

        // (b) Backfill the new intermediate stage for proposals where the
        //     client has submitted documents but staff hasn't approved yet.
        //     These were previously hidden inside "Documentos requisitados"
        //     alongside not-yet-submitted proposals.
        DB::table('proposals')
            ->where('stage', 'Documentos requisitados')
            ->whereNotNull('docs_submitted_at')
            ->whereNull('docs_approved_at')
            ->update(['stage' => 'Documentos em validação']);
    }

    public function down(): void
    {
        // Revert (b) first so we don't collide with (a) on the same row.
        DB::table('proposals')
            ->where('stage', 'Documentos em validação')
            ->update(['stage' => 'Documentos requisitados']);

        DB::table('proposals')
            ->where('stage', 'Documentos Aprovados')
            ->update(['stage' => 'Documentos Submetidos']);
    }
};
