<?php

use App\Models\InsurancePlan;
use App\Models\InsuranceRisk;
use App\Models\InsuranceProposal;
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
        if (! Schema::hasTable('personal_accidents_proposals')) {
            Schema::create('personal_accidents_proposals', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(InsuranceProposal::class)->nullable()->constrained()->onDelete('cascade');
                $table->foreignIdFor(InsurancePlan::class)->nullable()->constrained()->onDelete('cascade');
                $table->foreignIdFor(InsuranceRisk::class)->nullable()->constrained()->onDelete('cascade');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('personal_accidents_proposals');
    }
};
