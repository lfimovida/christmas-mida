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
        Schema::table('academy_quizzes', function (Blueprint $table) {
            $table->boolean('is_draft')->default(false)->after('is_active');
        });

        // Make module_id nullable for drafts (need to drop and recreate foreign key)
        $connection = Schema::getConnection();
        $dbName = $connection->getDatabaseName();
        $tablePrefix = $connection->getTablePrefix();
        $tableName = $tablePrefix . 'academy_quizzes';

        // Check if foreign key constraint exists
        $foreignKey = $connection->selectOne(
            "SELECT CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = ?
             AND TABLE_NAME = ?
             AND COLUMN_NAME = 'module_id'
             AND REFERENCED_TABLE_NAME IS NOT NULL",
            [$dbName, $tableName]
        );

        // Drop foreign key if it exists
        if ($foreignKey) {
            // Use raw SQL to drop by actual constraint name
            $connection->statement("ALTER TABLE `{$tableName}` DROP FOREIGN KEY `{$foreignKey->CONSTRAINT_NAME}`");
        }

        Schema::table('academy_quizzes', function (Blueprint $table) {
            $table->unsignedBigInteger('module_id')->nullable()->change();
            $table->foreign('module_id')->references('id')->on('academy_modules')->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('academy_quizzes', function (Blueprint $table) {
            $table->dropColumn('is_draft');
            // Note: We can't easily revert module_id to non-nullable if there are drafts
            // This would require data cleanup first
        });
    }
};
