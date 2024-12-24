<?php

use App\Models\InsurancePlan;
use App\Models\Proposal;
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
        Schema::create('health_holpitalization_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(Proposal::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(InsurancePlan::class)->nullable()->constrained()->onDelete('cascade');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('health_holpitalization_proposals');
    }
};
