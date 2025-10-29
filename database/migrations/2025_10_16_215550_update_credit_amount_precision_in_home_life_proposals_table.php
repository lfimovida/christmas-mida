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
        Schema::table('home_life_proposals', function (Blueprint $table) {
            $table->decimal('credit_amount', 15, 2)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('home_life_proposals', function (Blueprint $table) {
            $table->decimal('credit_amount', 10, 4)->change();
        });
    }
};
