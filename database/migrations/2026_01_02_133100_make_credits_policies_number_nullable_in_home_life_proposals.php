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
            $table->text('credits_number')->nullable()->change();
            $table->text('policies_number')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('home_life_proposals', function (Blueprint $table) {
            $table->text('credits_number')->nullable(false)->change();
            $table->text('policies_number')->nullable(false)->change();
        });
    }
};
