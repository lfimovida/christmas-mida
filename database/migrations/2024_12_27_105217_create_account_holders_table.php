<?php

use App\Models\FundingProposal;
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
        if (! Schema::hasTable('account_holders')) {
            Schema::create('account_holders', function (Blueprint $table) {
                $table->id();
                $table->string("name");
                $table->string("birth_date");
                $table->string("email");
                $table->string("phone_number");
                $table->foreignIdFor(FundingProposal::class)->constrained()->onDelete('cascade');
                $table->boolean('first_holder')->default(false);
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('account_holders');
    }
};
