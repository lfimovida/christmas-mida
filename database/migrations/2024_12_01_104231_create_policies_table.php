<?php

use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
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
        if (! Schema::hasTable('policies')) {
            Schema::create('policies', function (Blueprint $table) {
                $table->id();
                $table->string("number");
                $table->date('start_date');
                $table->date('cancel_date')->nullable();
                $table->decimal('base_api', 10, 4);
                $table->decimal('complementary_api', 10, 4);
                $table->string("taxpayer_number");
                $table->foreignIdFor(InsuranceType::class)->constrained()->onDelete('cascade');
                $table->foreignIdFor(PolicyStatus::class)->constrained()->onDelete('cascade');
                $table->foreignIdFor(PaymentSplitting::class)->nullable()->constrained()->onDelete('cascade');
                $table->foreignIdFor(User::class)->nullable()->constrained()->onDelete('set null');
                $table->foreignIdFor(Proposal::class)->nullable()->constrained()->onDelete('cascade');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('policies');
    }
};
