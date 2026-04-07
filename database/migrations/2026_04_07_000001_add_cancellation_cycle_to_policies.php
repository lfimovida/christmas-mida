<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tracks the commission cycle in which the cancellation was processed (notified to us via RVS),
     * not when the policy was actually cancelled in Real Vida. The actual cancel_date is kept for
     * the proportional clawback math.
     */
    public function up(): void
    {
        Schema::table('policies', function (Blueprint $table) {
            $table->smallInteger('cancellation_cycle_year')->nullable()->after('cancel_date');
            $table->tinyInteger('cancellation_cycle_month')->nullable()->after('cancellation_cycle_year');
            $table->index(['cancellation_cycle_year', 'cancellation_cycle_month'], 'idx_policies_cancellation_cycle');
        });
    }

    public function down(): void
    {
        Schema::table('policies', function (Blueprint $table) {
            $table->dropIndex('idx_policies_cancellation_cycle');
            $table->dropColumn(['cancellation_cycle_year', 'cancellation_cycle_month']);
        });
    }
};
