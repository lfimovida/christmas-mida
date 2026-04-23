<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Enforce "one calendar day per session" by splitting any existing session
 * whose start_time and end_time fall on different days into N contiguous
 * single-day sessions. Preserves the original time span (first day runs from
 * the original start time to end-of-day; middle days run all-day; last day
 * runs from start-of-day to the original end time).
 *
 * After this migration, the application enforces single-day sessions on
 * create/update.
 */
return new class extends Migration
{
    public function up(): void
    {
        $multidaySessions = DB::table('academy_schedule_sessions')
            ->whereNotNull('end_time')
            ->whereRaw('DATE(start_time) <> DATE(end_time)')
            ->orderBy('id')
            ->get();

        foreach ($multidaySessions as $session) {
            $start = Carbon::parse($session->start_time);
            $end = Carbon::parse($session->end_time);
            $scheduleId = $session->schedule_id;

            // Determine the base ordem: inherit from the original session so
            // the resulting daily sessions keep approximate position.
            $baseOrdem = (int) $session->ordem;

            // Delete the original multi-day row; we'll recreate daily rows.
            DB::table('academy_schedule_sessions')->where('id', $session->id)->delete();

            $cursor = $start->copy()->startOfDay();
            $endDay = $end->copy()->startOfDay();
            $dayIndex = 0;
            while ($cursor->lte($endDay)) {
                if ($cursor->isSameDay($start)) {
                    $dayStart = $start->copy();
                } else {
                    $dayStart = $cursor->copy()->startOfDay();
                }

                if ($cursor->isSameDay($end)) {
                    $dayEnd = $end->copy();
                } else {
                    $dayEnd = $cursor->copy()->endOfDay()->setSecond(0);
                }

                DB::table('academy_schedule_sessions')->insert([
                    'schedule_id' => $scheduleId,
                    'start_time' => $dayStart->toDateTimeString(),
                    'end_time' => $dayEnd->toDateTimeString(),
                    'ordem' => $baseOrdem * 100 + $dayIndex,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $cursor->addDay();
                $dayIndex++;
            }
        }

        // Re-normalise ordem per schedule so values are contiguous 0..N-1.
        $scheduleIds = DB::table('academy_schedule_sessions')->distinct()->pluck('schedule_id');
        foreach ($scheduleIds as $scheduleId) {
            $rows = DB::table('academy_schedule_sessions')
                ->where('schedule_id', $scheduleId)
                ->orderBy('ordem')
                ->orderBy('start_time')
                ->orderBy('id')
                ->get();
            foreach ($rows as $i => $row) {
                DB::table('academy_schedule_sessions')
                    ->where('id', $row->id)
                    ->update(['ordem' => $i]);
            }
        }
    }

    public function down(): void
    {
        // Cannot reliably re-merge the split rows into their original ranges
        // without stashing extra state at up() time. Intentionally a no-op.
    }
};
