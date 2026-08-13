<?php

use App\Models\Commission;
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
        if (! Schema::hasTable('commission_insurance_totals')) {
            Schema::create('commission_insurance_totals', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(Commission::class)->constrained()->onDelete('cascade');
                $table->enum('type', ['T', 'P', 'WP', 'WT']); // Team (T), Personal (P), Team Wallet(WT), Personal Wallet (WP)
                $table->decimal('active_api', 10, 4)->default(0.0);
                $table->decimal('active_charged', 10, 4)->default(0.0);
                $table->decimal('commission_receivable', 10, 4)->default(0.0);
                $table->decimal('bonus_receivable', 10, 4)->default(0.0);
                $table->decimal('cancelled_api', 10, 4)->default(0.0);
                $table->decimal('cancelled_charged', 10, 4)->default(0.0);
                $table->decimal('commission_refund', 10, 4)->default(0.0);
                $table->decimal('bonus_refund', 10, 4)->default(0.0);
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('commission_insurance_totals');
    }
};
