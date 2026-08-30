<?php

use App\Models\InsurancePlan;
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
        if (! Schema::hasTable('health_holpitalization_proposals')) {
            Schema::create('health_holpitalization_proposals', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(InsuranceProposal::class)->constrained()->onDelete('cascade');
                $table->foreignIdFor(InsurancePlan::class)->nullable()->constrained()->onDelete('cascade');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('health_holpitalization_proposals');
    }
};
