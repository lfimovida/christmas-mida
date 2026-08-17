<?php

use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Proposal;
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
        if (! Schema::hasTable('insurance_proposals')) {
            Schema::create('insurance_proposals', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(Proposal::class)->constrained()->onDelete('cascade');
                $table->foreignIdFor(InsuranceType::class)->constrained()->onDelete('cascade');
                $table->boolean('policyholder_first_insured')->default(false);
                $table->string('iban');
                $table->foreignIdFor(PaymentSplitting::class);
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('insurance_proposals');
    }
};
