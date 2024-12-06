<?php

use App\Models\BusinessSector;
use App\Models\HomeLifeInsurance;
use App\Models\HomeLifeInsuranceType;
use App\Models\InsurancePlan;
use App\Models\InsuranceType;
use App\Models\InsuredPerson;
use App\Models\PaymentSplitting;
use App\Models\ProposalStatus;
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
        Schema::create('proposals', function (Blueprint $table) {
            $table->id();
            $table->boolean('policyholder_first_insured')->default(false);
            // All the proposals have
            $table->string('iban');
            $table->text('notes')->nullable();
            $table->foreignIdFor(PaymentSplitting::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(BusinessSector::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(InsuranceType::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(ProposalStatus::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(User::class)->constrained()->onDelete('cascade');

            $table->foreignIdFor(InsurancePlan::class)->nullable()->constrained()->onDelete('cascade');

            // Specifics FullLife
            $table->string('insured_amount')->nullable();

            // Specifics HomeLife
            $table->foreignIdFor(HomeLifeInsuranceType::class)->nullable()->constrained()->onDelete('cascade');
            $table->string('loan_deadline')->nullable();
            $table->string('credit_amount')->nullable();
            $table->string('credit_bank')->nullable();
            $table->text('credits_number')->nullable();
            $table->text('policies_number')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('proposals');
    }
};
