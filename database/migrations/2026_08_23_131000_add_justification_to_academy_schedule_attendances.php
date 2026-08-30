<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-261 — a trainee whose absence is correctly justified is automatically moved
 * to the next training. Attendance already stores present/absent; this adds the
 * "justified" flag + free-text justification, plus a per-row marker of the
 * advance we performed (advanced_at / advanced_to_schedule_id) so the move is
 * idempotent — the daily record-attendance save never re-enrolls the trainee.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academy_schedule_attendances', function (Blueprint $table) {
            if (! Schema::hasColumn('academy_schedule_attendances', 'justified')) {
                $table->boolean('justified')->default(false)->after('status');
            }
            if (! Schema::hasColumn('academy_schedule_attendances', 'justification')) {
                // 1000 to match the recordAttendance validation (max:1000); a plain
                // string() is VARCHAR(255) and would 500 on a longer justification
                // under DB strict mode.
                $table->string('justification', 1000)->nullable()->after('justified');
            }
            if (! Schema::hasColumn('academy_schedule_attendances', 'advanced_at')) {
                $table->timestamp('advanced_at')->nullable()->after('justification');
            }
            if (! Schema::hasColumn('academy_schedule_attendances', 'advanced_to_schedule_id')) {
                $table->foreignId('advanced_to_schedule_id')
                    ->nullable()
                    ->after('advanced_at')
                    ->constrained('academy_schedules')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('academy_schedule_attendances', function (Blueprint $table) {
            if (Schema::hasColumn('academy_schedule_attendances', 'advanced_to_schedule_id')) {
                $table->dropForeign(['advanced_to_schedule_id']);
                $table->dropColumn('advanced_to_schedule_id');
            }
            foreach (['advanced_at', 'justification', 'justified'] as $col) {
                if (Schema::hasColumn('academy_schedule_attendances', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
