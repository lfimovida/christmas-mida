<?php

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\InsuredPerson;
use App\Models\PolicyStatus;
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
            $table->foreignIdFor(BusinessSector::class);
            $table->foreignIdFor(InsuranceType::class)->nullable();
            $table->foreignIdFor(InsuredPerson::class, 'policy_holder_person')->nullable();
            $table->foreignIdFor(InsuredPerson::class, 'first_insured_person')->nullable();
            $table->foreignIdFor(InsuredPerson::class, 'second_insured_person')->nullable();
            $table->foreignIdFor(InsuredPerson::class, 'third_insured_person')->nullable();
            $table->foreignIdFor(InsuredPerson::class, 'forth_insured_person')->nullable();
            $table->foreignIdFor(PolicyStatus::class)->nullable();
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
