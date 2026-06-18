<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The responsible formador is now designated per session (per day), not once
     * for the whole agendamento. Move responsible_trainer_id to the sessions table.
     */
    public function up(): void
    {
        // Idempotent: only add the destination column when it isn't there yet,
        // so the migration can be re-run after a partial/previous deploy.
        if (!Schema::hasColumn('academy_schedule_sessions', 'responsible_trainer_id')) {
            Schema::table('academy_schedule_sessions', function (Blueprint $table) {
                $table->foreignId('responsible_trainer_id')
                    ->nullable()
                    ->after('ordem')
                    ->constrained('academy_trainers')
                    ->nullOnDelete();
            });
        }

        // Backfill + drop the source column only while it still exists on
        // academy_schedules (skipped if a previous run already moved it).
        if (Schema::hasColumn('academy_schedules', 'responsible_trainer_id')) {
            // Every session inherits its schedule's current responsible.
            DB::statement('
                UPDATE academy_schedule_sessions s
                JOIN academy_schedules a ON a.id = s.schedule_id
                SET s.responsible_trainer_id = a.responsible_trainer_id
                WHERE a.responsible_trainer_id IS NOT NULL
            ');

            Schema::table('academy_schedules', function (Blueprint $table) {
                $table->dropForeign(['responsible_trainer_id']);
                $table->dropColumn('responsible_trainer_id');
            });
        }
    }

    public function down(): void
    {
        Schema::table('academy_schedules', function (Blueprint $table) {
            $table->foreignId('responsible_trainer_id')
                ->nullable()
                ->after('formador_id')
                ->constrained('academy_trainers')
                ->nullOnDelete();
        });

        // Restore the schedule-level value from the first session.
        DB::statement('
            UPDATE academy_schedules a
            JOIN academy_schedule_sessions s ON s.schedule_id = a.id AND s.ordem = 0
            SET a.responsible_trainer_id = s.responsible_trainer_id
        ');

        Schema::table('academy_schedule_sessions', function (Blueprint $table) {
            $table->dropForeign(['responsible_trainer_id']);
            $table->dropColumn('responsible_trainer_id');
        });
    }
};
