<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('policy_price_history')) {
            Schema::create('policy_price_history', function (Blueprint $table) {
                $table->id();
                $table->foreignId('policy_id')->constrained()->onDelete('cascade');
                $table->decimal('base_api', 10, 4);
                $table->decimal('complementary_api', 10, 4);
                $table->date('effective_date');
                $table->string('source')->nullable(); // 'rvs_import', 'carteira_import', 'manual'
                $table->timestamps();

                $table->index(['policy_id', 'effective_date'], 'idx_price_history_policy_date');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_price_history');
    }
};
