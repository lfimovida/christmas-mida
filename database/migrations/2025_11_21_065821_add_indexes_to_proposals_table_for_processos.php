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
        Schema::table('proposals', function (Blueprint $table) {
            $table->index('priority');
            $table->index('stage');
            $table->index('creator_id');
            $table->index(['business_sector_id', 'stage']);
            $table->index(['business_sector_id', 'priority']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropIndex(['priority']);
            $table->dropIndex(['stage']);
            $table->dropIndex(['creator_id']);
            $table->dropIndex(['business_sector_id', 'stage']);
            $table->dropIndex(['business_sector_id', 'priority']);
        });
    }
};
