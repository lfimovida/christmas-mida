<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
        $indexExists = fn (string $table, string $name) => !empty(DB::select(
            "SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$name]
        ));

        // idx_policies_ranking starts with policy_status_id and, after up(), is
        // the ONLY index backing the policies.policy_status_id foreign key: on a
        // fresh install the FK was created after this composite existed, so
        // InnoDB reused the existing composite instead of creating a dedicated
        // FK index. So we must recreate that
        // single-column index first; otherwise InnoDB refuses to drop the
        // composite (errno 1553 -> SQLSTATE HY000) and migrate:rollback breaks
        // for everyone, including the DatabaseMigrations trait (LF-100114, same
        // fix family as the 2026_07_20 simulation-maps migration).
        if (!$indexExists('policies', 'policies_policy_status_id_foreign')) {
            Schema::table('policies', function (Blueprint $table) {
                $table->index('policy_status_id', 'policies_policy_status_id_foreign');
            });
        }
        if ($indexExists('policies', 'idx_policies_ranking')) {
            Schema::table('policies', function (Blueprint $table) {
                $table->dropIndex('idx_policies_ranking');
            });
        }

        // idx_fundings_ranking is (deed_date, user_id); user_id is not the
        // leftmost column so it never backs the fundings.user_id FK — its own
        // single-column index does. This drop is safe on its own, but stays
        // guarded for repeatable rollbacks.
        if ($indexExists('fundings', 'idx_fundings_ranking')) {
            Schema::table('fundings', function (Blueprint $table) {
                $table->dropIndex('idx_fundings_ranking');
            });
        }
    }
};
