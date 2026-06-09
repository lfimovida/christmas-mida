<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Explicit commission attribution month for a funding.
     *
     * Previously the commission engine inferred a funding's month from the
     * `funding-deeded` ProposalStatusHistory timestamp, so a credit deeded in the
     * month AFTER its deed date silently slipped into the wrong commission month.
     * These columns let the financeira pick the month when marking the credit as
     * available for commission. Nullable so existing fundings keep their current
     * behaviour (the engine falls back to the status-history date when null).
     */
    public function up(): void
    {
        Schema::table('fundings', function (Blueprint $table) {
            $table->unsignedTinyInteger('commission_month')->nullable()->after('deed_amount');
            $table->unsignedSmallInteger('commission_year')->nullable()->after('commission_month');
        });
    }

    public function down(): void
    {
        Schema::table('fundings', function (Blueprint $table) {
            $table->dropColumn(['commission_month', 'commission_year']);
        });
    }
};
