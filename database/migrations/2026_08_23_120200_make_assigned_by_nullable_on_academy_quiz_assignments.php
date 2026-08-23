<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-258 (1st half) — the test is now auto-sent by a scheduled command when a
 * training session ends, so an assignment can be created with no acting user.
 * Make assigned_by nullable and switch its FK to nullOnDelete so a system-created
 * assignment survives, and a deleted user no longer cascades away the assignment.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Drop the existing cascade FK, relax the column, then re-add a nullOnDelete FK.
        Schema::table('academy_quiz_assignments', function (Blueprint $table) {
            $table->dropForeign(['assigned_by']);
        });

        Schema::table('academy_quiz_assignments', function (Blueprint $table) {
            $table->foreignId('assigned_by')->nullable()->change();
        });

        Schema::table('academy_quiz_assignments', function (Blueprint $table) {
            $table->foreign('assigned_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('academy_quiz_assignments', function (Blueprint $table) {
            $table->dropForeign(['assigned_by']);
        });

        Schema::table('academy_quiz_assignments', function (Blueprint $table) {
            $table->foreignId('assigned_by')->nullable(false)->change();
        });

        Schema::table('academy_quiz_assignments', function (Blueprint $table) {
            $table->foreign('assigned_by')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
