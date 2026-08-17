<?php

use App\Models\Policy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('policy_payments')) {
            Schema::create('policy_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(Policy::class)->constrained()->onDelete('cascade');
                $table->string('receipt_number', 50)->unique();
            
                // Financial data
                $table->decimal('premium_total', 10, 4)->nullable();
                $table->decimal('premium_commercial', 10, 4)->nullable();
                $table->decimal('commission_amount', 10, 4)->nullable();
            
                // Dates
                $table->date('emission_date')->nullable();
                $table->date('period_from')->nullable();
                $table->date('period_to')->nullable();
                $table->date('due_date')->nullable();
                $table->date('payment_date')->nullable();
            
                // Status tracking
                $table->enum('payment_status', ['paid', 'overdue', 'in_collection', 'cancelled', 'pending_cancellation'])->default('paid');
                $table->string('collection_status', 100)->nullable(); // "em cobrança", "anulado", "cobrado"
                $table->string('cobranca_type', 50)->nullable(); // "SDD", etc.
                $table->string('posicao_sdd', 100)->nullable();
                $table->integer('days_overdue')->default(0);
            
                // Policy type
                $table->string('policy_type', 50)->nullable(); // "NOVO/ 1º ANO", "CONTINUADO"
            
                // Import metadata
                $table->string('source_file', 255)->nullable(); // Which file this came from
                $table->timestamp('import_date')->nullable();
            
                $table->timestamps();
            
                // Indexes for performance
                $table->index('policy_id', 'idx_policy_payments_policy_id');
                $table->index('payment_status', 'idx_policy_payments_status');
                $table->index('due_date', 'idx_policy_payments_due_date');
                $table->index('receipt_number', 'idx_policy_payments_receipt');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('policy_payments');
    }
};

