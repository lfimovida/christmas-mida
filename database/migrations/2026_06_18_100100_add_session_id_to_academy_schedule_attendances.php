<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Attendance is now recorded per session (per day). Add session_id and move
     * the uniqueness constraint from (schedule, trainee) to (session, trainee).
     * schedule_id is kept (denormalized) so the per-class attendance rollup that
     * filters via the schedule relation keeps working.
     */
    public function up(): void
    {
        // Idempotent: if a previous (re-timestamped) deploy already added session_id
        // it also performed the backfill and unique-constraint swap below, so skip.
        if (Schema::hasColumn('academy_schedule_attendances', 'session_id')) {
            return;
        }

        Schema::table('academy_schedule_attendances', function (Blueprint $table) {
            $table->foreignId('session_id')
                ->nullable()
                ->after('schedule_id')
                ->constrained('academy_schedule_sessions')
                ->cascadeOnDelete();
        });

        // Backfill: attach each existing attendance row to its schedule's first session.
        DB::statement('
            UPDATE academy_schedule_attendances att
            JOIN (
                SELECT schedule_id, MIN(ordem) AS min_ordem
                FROM academy_schedule_sessions
                GROUP BY schedule_id
            ) f ON f.schedule_id = att.schedule_id
            JOIN academy_schedule_sessions s
                ON s.schedule_id = att.schedule_id AND s.ordem = f.min_ordem
            SET att.session_id = s.id
        ');

        Schema::table('academy_schedule_attendances', function (Blueprint $table) {
            // On a FRESH install the schedule_id FK is backed by the composite
            // unique index below (InnoDB reused it at create time), so dropping
            // that unique fails on MariaDB with errno 1553. Give schedule_id its
            // own index first — harmless where one already exists historically.
            $table->index('schedule_id');
            $table->dropUnique(['schedule_id', 'trainee_id']);
            $table->unique(['session_id', 'trainee_id']);
        });
    }

    public function down(): void
    {
        // Drop the session_id FK BEFORE the index that backs it. After up(), the
        // (session_id, trainee_id) unique is the session_id FK's only backing
        // index, so InnoDB refuses to drop that unique while the FK exists
        // (errno 1553 -> SQLSTATE HY000). Dropping the FK first frees the index.
        // (LF-100114 — same fix family as the 2026_07_20 simulation-maps and
        // 2026_06_22 ranking-index migrations.)
        Schema::table('academy_schedule_attendances', function (Blueprint $table) {
            $table->dropForeign(['session_id']);
        });

        Schema::table('academy_schedule_attendances', function (Blueprint $table) {
            $table->dropUnique(['session_id', 'trainee_id']);
            // Restore the original uniqueness and remove the helper index up()
            // added on schedule_id, so up() can create it again on a re-run.
            // NOTE: destructive on populated data — up() moved uniqueness from
            // (schedule_id, trainee_id) to (session_id, trainee_id), so a trainee
            // with attendance across two sessions of the same schedule now
            // collides and this recreate raises 1062. Fine for empty/rollback-only
            // use; on real data, de-duplicate before rolling back.
            $table->unique(['schedule_id', 'trainee_id']);
            $table->dropIndex(['schedule_id']);
            $table->dropColumn('session_id');
        });
    }
};
