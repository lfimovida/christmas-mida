<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Composite index so the ranking query can use a B-tree seek on
        // policy_status_id + start_date range instead of a full table scan.
        Schema::table('policies', function (Blueprint $table) {
            $table->index(['policy_status_id', 'start_date', 'user_id'], 'idx_policies_ranking');
        });

        // Composite index for the funding production query (deed_date range + user_id).
        Schema::table('fundings', function (Blueprint $table) {
            $table->index(['deed_date', 'user_id'], 'idx_fundings_ranking');
        });
    }

    public function down(): void
    {
        Schema::table('policies', function (Blueprint $table) {
            $table->dropIndex('idx_policies_ranking');
        });

        Schema::table('fundings', function (Blueprint $table) {
            $table->dropIndex('idx_fundings_ranking');
        });
    }
};
