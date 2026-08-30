<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academy_schedule_sessions')) {
            Schema::create('academy_schedule_sessions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('schedule_id')->constrained('academy_schedules')->onDelete('cascade');
                $table->dateTime('start_time');
                $table->dateTime('end_time')->nullable();
                $table->unsignedInteger('ordem')->default(0);
                $table->timestamps();

                $table->index(['schedule_id', 'start_time']);
            });

            // Backfill: every existing schedule becomes a schedule with 1 session
            // carrying its original start_time/end_time. Inside the hasTable guard:
            // if the table already exists (dump/restore drift) it was backfilled
            // when originally created — running it again would duplicate sessions.
            $now = now();
            DB::table('academy_schedules')
                ->select('id', 'start_time', 'end_time')
                ->orderBy('id')
                ->chunkById(500, function ($schedules) use ($now) {
                    $rows = $schedules->map(fn ($s) => [
                        'schedule_id' => $s->id,
                        'start_time' => $s->start_time,
                        'end_time' => $s->end_time,
                        'ordem' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all();
                    if (!empty($rows)) {
                        DB::table('academy_schedule_sessions')->insert($rows);
                    }
                });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('academy_schedule_sessions');
    }
};
