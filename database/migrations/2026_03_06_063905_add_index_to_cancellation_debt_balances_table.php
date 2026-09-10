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
        Schema::table('cancellation_debt_balances', function (Blueprint $table) {
            $table->index(['user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // The (user_id, created_at) index starts with user_id and, after up(),
        // is the only index backing the cancellation_debt_balances.user_id
        // foreign key: on a fresh install the FK was created after this composite
        // existed, so InnoDB reused the existing composite instead of creating a
        // dedicated FK index. Recreate that single-column index first, otherwise
        // InnoDB refuses to drop the composite (errno 1553). (LF-100114 — same
        // fix family as the other ranking/index migrations.)
        $indexExists = fn (string $name) => !empty(DB::select(
            "SHOW INDEX FROM `cancellation_debt_balances` WHERE Key_name = ?", [$name]
        ));

        if (!$indexExists('cancellation_debt_balances_user_id_foreign')) {
            Schema::table('cancellation_debt_balances', function (Blueprint $table) {
                $table->index('user_id', 'cancellation_debt_balances_user_id_foreign');
            });
        }
        if ($indexExists('cancellation_debt_balances_user_id_created_at_index')) {
            Schema::table('cancellation_debt_balances', function (Blueprint $table) {
                $table->dropIndex(['user_id', 'created_at']);
            });
        }
    }
};
