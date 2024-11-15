<?php

use App\Models\FullLifeInsurance;
use App\Models\HealthHospitalizationInsurance;
use App\Models\HomeLifeInsurance;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\PersonalAccidentsInsurance;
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
        Schema::create('insurance_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignIdFor(InsuranceType::class)->nullable();
            $table->foreignIdFor(PaymentSplitting::class)->nullable();
            $table->foreignIdFor(FullLifeInsurance::class)->nullable();
            $table->foreignIdFor(HomeLifeInsurance::class)->nullable();
            $table->foreignIdFor(HealthHospitalizationInsurance::class)->nullable();
            $table->foreignIdFor(PersonalAccidentsInsurance::class)->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('insurance_policies');
    }
};
