<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-148 — assignment-based Gestor(a) de Crédito model. A credit process
     * (proposals with business_sector_id = 2) can be assigned directly to a GC
     * (CreditTeamManager) who becomes responsible for its follow-up. NULL does
     * NOT mean the Super Gestor(a) de Crédito (CreditManager) owns it: it means
     * nobody has been assigned yet, and the process shows up in the "Por
     * Atribuir" triage queue awaiting a manual decision. No data backfill here —
     * rollout backfills are run manually via the idempotent
     * `gc:backfill-assignments {gcUserId}` command, followed by
     * `gc:assign-remaining-to-super` (in that order).
     */
    public function up(): void
    {
        if (! Schema::hasColumn('proposals', 'credit_manager_id')) {
            Schema::table('proposals', function (Blueprint $table) {
                // constrained() gives the column a backing index on MySQL, so no
                // explicit ->index() is needed on top of the FK.
                $table->foreignId('credit_manager_id')
                    ->nullable()
                    ->after('assigned_id')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('proposals', 'credit_manager_id')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->dropConstrainedForeignId('credit_manager_id');
            });
        }
    }
};
