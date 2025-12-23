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
        $connection = Schema::getConnection();
        $dbName = $connection->getDatabaseName();
        $tablePrefix = $connection->getTablePrefix();
        $tableName = $tablePrefix . 'academy_quiz_questions';
        $sectionsTableName = $tablePrefix . 'academy_quiz_sections';
        $constraintName = $tableName . '_section_id_foreign';

        // Ensure both tables are using InnoDB engine (required for foreign keys)
        $connection->statement("ALTER TABLE `{$tableName}` ENGINE=InnoDB");
        $connection->statement("ALTER TABLE `{$sectionsTableName}` ENGINE=InnoDB");

        // Check if foreign key constraint already exists
        $foreignKeyExists = $connection->selectOne(
            "SELECT CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = ?
             AND TABLE_NAME = ?
             AND CONSTRAINT_NAME = ?",
            [$dbName, $tableName, $constraintName]
        );

        // If column exists but foreign key doesn't, drop the column first to recreate it properly
        if (Schema::hasColumn('academy_quiz_questions', 'section_id') && !$foreignKeyExists) {
            Schema::table('academy_quiz_questions', function (Blueprint $table) {
                $table->dropColumn('section_id');
            });
        }

        // Create column if it doesn't exist
        if (!Schema::hasColumn('academy_quiz_questions', 'section_id')) {
            Schema::table('academy_quiz_questions', function (Blueprint $table) {
                $table->unsignedBigInteger('section_id')->nullable()->after('quiz_id');
            });
        }

        // Add foreign key constraint if it doesn't exist
        if (!$foreignKeyExists) {
            // Use raw SQL to ensure exact type matching
            $connection->statement("
                ALTER TABLE `{$tableName}`
                ADD CONSTRAINT `{$constraintName}`
                FOREIGN KEY (`section_id`)
                REFERENCES `{$sectionsTableName}` (`id`)
                ON DELETE SET NULL
            ");
        }

        // Check if composite index already exists
        $indexName = $tableName . '_section_id_ordem_index';
        $indexExists = $connection->selectOne(
            "SELECT INDEX_NAME
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ?
             AND TABLE_NAME = ?
             AND INDEX_NAME = ?",
            [$dbName, $tableName, $indexName]
        );

        if (!$indexExists) {
            Schema::table('academy_quiz_questions', function (Blueprint $table) {
                $table->index(['section_id', 'ordem']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('academy_quiz_questions', function (Blueprint $table) {
            $table->dropForeign(['section_id']);
            $table->dropIndex(['section_id', 'ordem']);
            $table->dropColumn('section_id');
        });
    }
};
