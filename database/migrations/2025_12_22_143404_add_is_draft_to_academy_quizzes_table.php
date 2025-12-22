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
        Schema::table('academy_quizzes', function (Blueprint $table) {
            $table->dropForeign(['module_id']);
        });
        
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
