<?php

use App\Models\InsurancePlan;
use App\Models\InsuranceType;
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
        if (! Schema::hasTable('insurance_coverages')) {
            Schema::create('insurance_coverages', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->foreignIdFor(InsurancePlan::class)->nullable()->constrained()->onDelete('set null');
                $table->foreignIdFor(InsuranceType::class)->constrained()->onDelete('cascade');
                $table->boolean('mandatory')->default(false);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('insurance_coverages');
    }
};
