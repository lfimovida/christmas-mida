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
            // Drop the foreign key constraint
            $table->dropForeign(['creator_id']);
            
            // Make the column nullable
            $table->unsignedBigInteger('creator_id')->nullable()->change();
            
            // Re-add the foreign key constraint (nullable foreign keys are allowed)
            $table->foreign('creator_id')->references('id')->on('users')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            // Drop the foreign key constraint
            $table->dropForeign(['creator_id']);
            
            // Make the column not nullable again
            $table->unsignedBigInteger('creator_id')->nullable(false)->change();
            
            // Re-add the foreign key constraint
            $table->foreign('creator_id')->references('id')->on('users')->onDelete('cascade');
        });
    }
};
