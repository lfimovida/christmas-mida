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
 *
 * No foreign keys on purpose. rvs_sync_id / policy_id / owner_user_id are
 * plain indexed columns: an FK made this migration fail on an environment where
 * the referenced table differed (errno 150), and it left the table created but
 * the migration unrecorded, so re-running then hit "table already exists". The
 * constraints bought nothing here — every read already tolerates a missing
 * relation, because RVS reports policies the platform does not know about.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Idempotent: a previous run may have created the table and then failed
        // on a constraint, leaving the migration unrecorded.
        if (Schema::hasTable('rvs_snapshot_receipts')) {
            return;
        }

        Schema::create('rvs_snapshot_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('rvs_sync_id')->nullable()->index();

            // One of the five RVS reports: in_collection, overdue,
            // pending_cancellation, paid, cancelled.
            $table->string('report', 32)->index();

            $table->string('receipt_number')->nullable();
            $table->unsignedBigInteger('policy_id')->nullable()->index();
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
