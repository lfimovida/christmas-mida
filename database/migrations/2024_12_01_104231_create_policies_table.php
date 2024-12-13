<?php

use App\Models\InsuranceType;
use App\Models\PolicyStatus;
use App\Models\Proposal;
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
        Schema::create('policies', function (Blueprint $table) {
            $table->id();
            $table->string("policy_code");
            $table->string("policy_number");
            $table->timestamp('register_date')->nullable();
            $table->timestamp('cancel_date')->nullable();
            $table->integer("base_api")->nullable();
            $table->integer("complementary_api")->nullable();
            $table->foreignIdFor(InsuranceType::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(PolicyStatus::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(User::class)->constrained()->onDelete('set null');
            $table->foreignIdFor(Proposal::class)->constrained()->onDelete('cascade');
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
