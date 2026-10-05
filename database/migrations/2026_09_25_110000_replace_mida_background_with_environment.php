<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The earlier JSON column contains local 2D metadata; retain it for audit only.
        Schema::table('mida_visual_releases', function (Blueprint $table) {
            $table->json('environment')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mida_visual_releases', function (Blueprint $table) {
            $table->dropColumn('environment');
        });
    }
};
