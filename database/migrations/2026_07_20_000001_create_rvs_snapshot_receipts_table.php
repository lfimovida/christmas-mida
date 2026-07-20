<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Real Vida dashboard mirror, kept apart from the accounting ledger.
 *
 * policy_payments is where commissions and clawbacks are computed from, so
 * writing the RVS reports into it forced a choice between showing the client
 * the right numbers and leaving the money alone. This table removes the
 * conflict: "Sincronização RVS" writes only here, and the dashboard reads only
 * here, so a sync can no longer influence a commission close by construction.
 *
 * It is a SNAPSHOT, not a history: each sync replaces the rows of the reports
 * it carries. That is what makes the counters agree with the RVS dashboard,
 * which likewise always shows the current position.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rvs_snapshot_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rvs_sync_id')->nullable()->constrained('rvs_syncs')->nullOnDelete();

            // One of the five RVS reports: in_collection, overdue,
            // pending_cancellation, paid, cancelled.
            $table->string('report', 32)->index();

            $table->string('receipt_number')->nullable()->index();
            $table->foreignId('policy_id')->nullable()->constrained('policies')->nullOnDelete();
            $table->string('policy_number')->nullable()->index();
            $table->unsignedBigInteger('owner_user_id')->nullable()->index();

            $table->string('holder_name')->nullable();
            $table->string('taxpayer_number', 32)->nullable()->index();
            $table->string('product')->nullable();
            $table->string('policy_type')->nullable();

            $table->decimal('premium_total', 12, 2)->nullable();
            $table->decimal('premium_commercial', 12, 2)->nullable();
            $table->decimal('commission_amount', 12, 2)->nullable();

            $table->date('emission_date')->nullable();
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();
            $table->date('due_date')->nullable();
            $table->date('collection_date')->nullable();
            $table->date('cancellation_date')->nullable();

            $table->integer('days_overdue')->default(0);
            $table->string('situacao')->nullable();
            $table->string('cobranca_type')->nullable();
            $table->string('posicao_sdd')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rvs_snapshot_receipts');
    }
};
