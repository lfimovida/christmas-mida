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
        // Find any foreign key on the created_by column
        $foreignKey = DB::selectOne("
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'process_notes'
            AND COLUMN_NAME = 'created_by'
            AND REFERENCED_TABLE_NAME IS NOT NULL
            LIMIT 1
        ");

        // If created_by exists and user_id doesn't, rename it
        if (Schema::hasColumn('process_notes', 'created_by') && !Schema::hasColumn('process_notes', 'user_id')) {
            // Drop the foreign key first if it exists
            if ($foreignKey && isset($foreignKey->CONSTRAINT_NAME)) {
                DB::statement("ALTER TABLE `process_notes` DROP FOREIGN KEY `{$foreignKey->CONSTRAINT_NAME}`");
            }
            // Rename the column
            DB::statement('ALTER TABLE `process_notes` CHANGE `created_by` `user_id` BIGINT UNSIGNED NOT NULL');
            // Add the foreign key back with the new name
            Schema::table('process_notes', function (Blueprint $table) {
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            });
        } elseif (Schema::hasColumn('process_notes', 'created_by') && Schema::hasColumn('process_notes', 'user_id')) {
            // Both columns exist, drop created_by and its foreign key
            if ($foreignKey && isset($foreignKey->CONSTRAINT_NAME)) {
                DB::statement("ALTER TABLE `process_notes` DROP FOREIGN KEY `{$foreignKey->CONSTRAINT_NAME}`");
            }
            Schema::table('process_notes', function (Blueprint $table) {
                $table->dropColumn('created_by');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Find any foreign key on the user_id column
        $foreignKey = DB::selectOne("
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'process_notes'
            AND COLUMN_NAME = 'user_id'
            AND REFERENCED_TABLE_NAME IS NOT NULL
            LIMIT 1
        ");

        if (Schema::hasColumn('process_notes', 'user_id') && !Schema::hasColumn('process_notes', 'created_by')) {
            // Drop the foreign key if it exists
            if ($foreignKey && isset($foreignKey->CONSTRAINT_NAME)) {
                DB::statement("ALTER TABLE `process_notes` DROP FOREIGN KEY `{$foreignKey->CONSTRAINT_NAME}`");
            }
            // Rename back to created_by
            DB::statement('ALTER TABLE `process_notes` CHANGE `user_id` `created_by` BIGINT UNSIGNED NOT NULL');
            // Add the foreign key back
            Schema::table('process_notes', function (Blueprint $table) {
                $table->foreign('created_by')->references('id')->on('users')->onDelete('cascade');
            });
        }
    }
};
