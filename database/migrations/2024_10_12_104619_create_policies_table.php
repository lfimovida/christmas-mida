<?php

use App\Models\BusinessSector;
use App\Models\FullLifeInsurance;
use App\Models\FundingPolicy;
use App\Models\HealthHospitalizationInsurance;
use App\Models\HomeLifeInsurance;
use App\Models\InsurancePolicy;
use App\Models\InsuranceType;
use App\Models\InsuredPerson;
use App\Models\PaymentSplitting;
use App\Models\PersonalAccidentsInsurance;
use App\Models\PolicyStatus;
use App\Models\ProposalStatus;
use App\Models\User;
use Faker\Provider\ar_EG\Payment;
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
        Schema::create('policies', function (Blueprint $table) {
            $table->id();
            $table->string("policy_number");
            $table->timestamp('register_date')->nullable();
            $table->integer("base_API")->nullable();
            $table->integer("complementary_API")->nullable();
            $table->foreignIdFor(BusinessSector::class);
            $table->foreignIdFor(PolicyStatus::class)->nullable();
            $table->foreignIdFor(InsurancePolicy::class)->nullable();
            $table->foreignIdFor(FundingPolicy::class)->nullable();
            $table->foreignIdFor(User::class);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('policies');
    }
};
