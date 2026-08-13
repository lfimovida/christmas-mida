<?php

use App\Models\InsuranceCoverage;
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
        if (! Schema::hasTable('proposal_insurance_coverage')) {
            Schema::create('proposal_insurance_coverage', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(InsuranceProposal::class)->constrained()->onDelete('cascade');
                $table->foreignIdFor(InsuranceCoverage::class)->constrained()->onDelete('cascade');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('proposal_insurance_coverage');
    }
};
