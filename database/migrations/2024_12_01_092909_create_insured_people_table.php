<?php

use App\Models\Gender;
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
        if (! Schema::hasTable('insured_people')) {
            Schema::create('insured_people', function (Blueprint $table) {
                $table->id();
                $table->string("name");
                $table->string("taxpayer_number");
                $table->string("citizen_card");
                $table->string("citizen_card_expiration");
                $table->string("birth_date");
                $table->string("citizenship");
                $table->foreignIdFor(Gender::class)->constrained()->onDelete('cascade');
                $table->string("email");
                $table->string("phone_number");
                $table->string("address");
                $table->string("zip_code");
                $table->string("marital_status");
                $table->string("profession");
                $table->string("weight");
                $table->string("height");
                $table->text("health_issues");
                $table->foreignIdFor(InsuranceProposal::class)->constrained()->onDelete('cascade');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('insured_people');
    }
};
