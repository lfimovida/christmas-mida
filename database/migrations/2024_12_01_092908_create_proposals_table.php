<?php

use App\Models\BusinessSector;
use App\Models\InsuranceType;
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
            $table->foreignIdFor(InsuranceType::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(BusinessSector::class)->constrained()->onDelete('cascade');
            // All the proposals have
            $table->boolean('policyholder_first_insured')->default(false);
            $table->string('iban');
            $table->foreignIdFor(PaymentSplitting::class);
            $table->foreignIdFor(ProposalStatus::class)->constrained()->onDelete('cascade');
            $table->foreignIdFor(User::class, 'creator_id')->constrained('users')->onDelete('cascade');
            $table->text('notes')->nullable();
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
