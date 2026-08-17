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
        if (! Schema::hasTable('commission_funding_totals')) {
            Schema::create('commission_funding_totals', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(Commission::class)->constrained()->onDelete('cascade');
                $table->enum('type', ['P', 'T']); // Personal (P), Team (T)
                $table->decimal('total_deed_amount', 10, 4)->default(0.0);
                $table->decimal('commission_receivable', 10, 4)->default(0.0);
                $table->decimal('royal_receivable', 10, 4)->default(0.0);
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('commission_funding_totals');
    }
};
