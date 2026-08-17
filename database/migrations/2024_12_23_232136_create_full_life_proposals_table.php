<?php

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
        if (! Schema::hasTable('full_life_proposals')) {
            Schema::create('full_life_proposals', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(InsuranceProposal::class)->constrained()->onDelete('cascade');
                $table->string('insured_amount');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('full_life_proposals');
    }
};
