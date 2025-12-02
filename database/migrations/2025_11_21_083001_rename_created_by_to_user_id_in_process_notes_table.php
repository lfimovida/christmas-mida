<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('process_notes', function (Blueprint $table) {
            // If created_by exists and user_id doesn't, rename it
            if (Schema::hasColumn('process_notes', 'created_by') && !Schema::hasColumn('process_notes', 'user_id')) {
                // Drop the foreign key first
                $table->dropForeign(['created_by']);
                // Rename the column
                DB::statement('ALTER TABLE `process_notes` CHANGE `created_by` `user_id` BIGINT UNSIGNED NOT NULL');
                // Add the foreign key back with the new name
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            } elseif (Schema::hasColumn('process_notes', 'created_by') && Schema::hasColumn('process_notes', 'user_id')) {
                // Both columns exist, drop created_by and its foreign key
                $table->dropForeign(['created_by']);
                $table->dropColumn('created_by');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('process_notes', function (Blueprint $table) {
            if (Schema::hasColumn('process_notes', 'user_id') && !Schema::hasColumn('process_notes', 'created_by')) {
                // Drop the foreign key
                $table->dropForeign(['user_id']);
                // Rename back to created_by
                DB::statement('ALTER TABLE `process_notes` CHANGE `user_id` `created_by` BIGINT UNSIGNED NOT NULL');
                // Add the foreign key back
                $table->foreign('created_by')->references('id')->on('users')->onDelete('cascade');
            }
        });
    }
};
