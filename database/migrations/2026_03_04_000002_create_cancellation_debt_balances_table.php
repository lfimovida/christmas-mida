<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('cancellation_debt_balances')) {
            Schema::create('cancellation_debt_balances', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('entry_type'); // imported, debt_created, manual_recovery, manual_adjustment
                $table->decimal('amount', 15, 2); // positive = debt added, negative = debt recovered
                $table->decimal('balance_after', 15, 2); // running debt balance after this entry
                $table->string('description')->nullable();
                $table->foreignId('commission_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cancellation_debt_balances');
    }
};
