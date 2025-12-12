<?php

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
        Schema::table('funding_proposals', function (Blueprint $table) {
            // Increase precision to allow larger values (up to 999,999,999,999.99)
            $table->decimal('requested_capital', 15, 2)->change();
            $table->decimal('loan_capital', 15, 2)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('funding_proposals', function (Blueprint $table) {
            // Revert to original precision
            $table->decimal('requested_capital', 10, 4)->change();
            $table->decimal('loan_capital', 10, 4)->nullable()->change();
        });
    }
};
