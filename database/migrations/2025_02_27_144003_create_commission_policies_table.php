<?php

use App\Models\Commission;
use App\Models\User;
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
        if (! Schema::hasTable('commission_policies')) {
            Schema::create('commission_policies', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(Commission::class)->constrained()->onDelete('cascade');
                $table->enum('status', ['A', 'C']); // Active (A) or Cancelled (C)
                $table->enum('type', ['T', 'P', 'WP', 'WT']); // Team (T), Personal (P), Team Wallet(WT), Personal Wallet(PT)
                $table->string('policy_number');
                $table->date('start_date');
                $table->date('cancel_date')->nullable();
                $table->string('nif');
                $table->string('insurance_type');
                $table->string('payment_splitting');
                $table->decimal('total_api', 10, 4);
                $table->decimal('total_commission', 10, 4);
                $table->decimal('charged_base_ammount', 10, 4);
                $table->decimal('base_api', 10, 4);
                $table->decimal('base_rate', 5, 4);
                $table->decimal('base_commission', 10, 4);
                $table->decimal('charged_complementary_ammount', 10, 4);
                $table->decimal('complementary_api', 10, 4);
                $table->decimal('complementary_rate', 5, 4);
                $table->decimal('complementary_commission', 10, 4);
                $table->integer('months_paid')->default(0);
                $table->foreignIdFor(User::class)->constrained()->onDelete('cascade');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('commission_policies');
    }
};
