<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * History of "Sincronização RVS" runs: uploading RVS files to refresh
     * policy/payment status WITHOUT generating commissions. One row per upload
     * batch, so the financial team can see when status data was last refreshed.
     */
    public function up(): void
    {
        if (! Schema::hasTable('rvs_syncs')) {
            Schema::create('rvs_syncs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->unsignedTinyInteger('month');
                $table->unsignedSmallInteger('year');
                $table->json('files')->nullable();          // list of uploaded file labels
                $table->json('stats')->nullable();          // aggregated importer stats
                $table->unsignedInteger('policies_matched')->default(0);
                $table->unsignedInteger('payments_written')->default(0);
                $table->unsignedInteger('unmatched_count')->default(0);
                $table->unsignedInteger('at_risk_notified')->default(0);
                $table->timestamps();

                $table->index(['year', 'month']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rvs_syncs');
    }
};
