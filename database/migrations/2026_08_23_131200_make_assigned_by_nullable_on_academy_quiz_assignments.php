<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
        // Drop the existing FK if present. Guarded: on a DB where the FK was never
        // created (re-timestamped/partial deploys — the staging-farm "post-import
        // orphan" trap) an unconditional dropForeign fails with SQLSTATE 1091 and
        // aborts the whole migration run.
        if ($this->hasForeignKey('academy_quiz_assignments', 'assigned_by')) {
            Schema::table('academy_quiz_assignments', function (Blueprint $table) {
                $table->dropForeign(['assigned_by']);
            });
        }

        Schema::table('academy_quiz_assignments', function (Blueprint $table) {
            $table->foreignId('assigned_by')->nullable()->change();
        });

        // Re-add only if it isn't somehow already there.
        if (! $this->hasForeignKey('academy_quiz_assignments', 'assigned_by')) {
            Schema::table('academy_quiz_assignments', function (Blueprint $table) {
                $table->foreign('assigned_by')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    /**
     * Whether a foreign key on the given column exists. Uses KEY_COLUMN_USAGE
     * (an equality lookup, not the information_schema.statistics WHERE that hangs
     * on this MariaDB).
     */
    private function hasForeignKey(string $table, string $column): bool
    {
        $rows = DB::select(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?
               AND REFERENCED_TABLE_NAME IS NOT NULL',
            [DB::getDatabaseName(), $table, $column]
        );

        return !empty($rows);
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
