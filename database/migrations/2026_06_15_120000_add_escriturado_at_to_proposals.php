<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->timestamp('escriturado_at')->nullable()->after('stage');
        });

        // Backfill existing "Escriturado" proposals so they appear in the right
        // monthly folder: prefer the funding deed date, otherwise fall back to
        // the proposal's last-updated timestamp.
        DB::statement("
            UPDATE proposals p
            LEFT JOIN fundings f ON f.proposal_id = p.id
            SET p.escriturado_at = COALESCE(f.deed_date, p.updated_at)
            WHERE p.stage = 'Escriturado'
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn('escriturado_at');
        });
    }
};
