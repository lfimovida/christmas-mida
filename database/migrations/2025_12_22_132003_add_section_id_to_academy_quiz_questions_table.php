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
        // Check if column already exists (in case migration partially ran)
        if (!Schema::hasColumn('academy_quiz_questions', 'section_id')) {
            Schema::table('academy_quiz_questions', function (Blueprint $table) {
                $table->unsignedBigInteger('section_id')->nullable()->after('quiz_id');
            });
        }

        // Check if foreign key constraint already exists
        $connection = Schema::getConnection();
        $dbName = $connection->getDatabaseName();
        $tableName = 'academy_quiz_questions';
        $constraintName = $connection->getTablePrefix() . $tableName . '_section_id_foreign';

        $foreignKeyExists = $connection->selectOne(
            "SELECT CONSTRAINT_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = ?
             AND TABLE_NAME = ?
             AND CONSTRAINT_NAME = ?",
            [$dbName, $tableName, $constraintName]
        );

        if (!$foreignKeyExists) {
            Schema::table('academy_quiz_questions', function (Blueprint $table) {
                $table->foreign('section_id')
                      ->references('id')
                      ->on('academy_quiz_sections')
                      ->onDelete('set null');
            });
        }

        // Check if composite index already exists
        $indexName = $connection->getTablePrefix() . $tableName . '_section_id_ordem_index';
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
