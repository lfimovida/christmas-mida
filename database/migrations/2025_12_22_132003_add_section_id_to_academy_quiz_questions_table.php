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
        Schema::table('academy_quiz_questions', function (Blueprint $table) {
            $table->unsignedBigInteger('section_id')->nullable()->after('quiz_id');
        });

        Schema::table('academy_quiz_questions', function (Blueprint $table) {
            $table->foreign('section_id')
                  ->references('id')
                  ->on('academy_quiz_sections')
                  ->onDelete('set null');
            $table->index(['section_id', 'ordem']);
        });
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
