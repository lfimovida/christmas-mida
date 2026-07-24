<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-148 — assignment-based Gestor(a) de Crédito model. A credit process
     * (proposals with business_sector_id = 2) can be assigned directly to a GC
     * (CreditTeamManager) who becomes responsible for its follow-up. NULL means
     * unassigned → the Super Gestor(a) de Crédito (CreditManager) owns it by
     * default. No data backfill here — rollout backfills are run manually via
     * the idempotent `gc:backfill-assignments {gcUserId}` command.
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
