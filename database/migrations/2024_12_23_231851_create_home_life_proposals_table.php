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
        if (! Schema::hasTable('home_life_proposals')) {
            Schema::create('home_life_proposals', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(InsuranceProposal::class)->nullable()->constrained()->onDelete('cascade');
                $table->foreignId('type_id')->constrained('home_life_insurance_types')->onDelete('cascade');
                $table->string('loan_deadline');
                $table->decimal('credit_amount', 10, 4);
                $table->string('creditor_bank');
                $table->text('credits_number');
                $table->text('policies_number');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('home_life_proposals');
    }
};
