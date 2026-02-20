<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Reset assigned_id and assigned_at to NULL for all proposals where
     * assigned_id was backfilled from creator_id. These were never truly
     * reassigned by a manager — the responsible person should only be set
     * when explicitly assigned via the reassignment feature.
     */
    public function up(): void
    {
        $updated = DB::table('proposals')
            ->whereColumn('assigned_id', 'creator_id')
            ->update([
                'assigned_id' => null,
                'assigned_at' => null,
            ]);

        echo "Reset assigned_id and assigned_at to NULL on {$updated} proposals.\n";
    }

    /**
     * Reverse the migrations.
     *
     * Re-backfill assigned_id from creator_id (original backfill behaviour).
     */
    public function down(): void
    {
        $updated = DB::table('proposals')
            ->whereNull('assigned_id')
            ->whereNotNull('creator_id')
            ->update([
                'assigned_id' => DB::raw('creator_id'),
                'assigned_at' => DB::raw('created_at'),
            ]);

        echo "Re-backfilled assigned_id from creator_id on {$updated} proposals.\n";
    }
};
