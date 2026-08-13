<?php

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
        if (! Schema::hasTable('commission_adjustments')) {
            Schema::create('commission_adjustments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('commission_id')->constrained('commissions')->onDelete('cascade');
                $table->string('description');
                $table->decimal('amount', 15, 2);
                $table->enum('category', ['correction', 'bonus', 'penalty', 'other'])->default('other');
                $table->foreignId('created_by')->constrained('users');
                $table->foreignId('updated_by')->nullable()->constrained('users');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('commission_adjustments');
    }
};
