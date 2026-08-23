<?php

namespace App\Services\Academy;

use App\Models\AcademyClassEnrollment;
use App\Models\AcademySchedule;
use App\Models\AcademyScheduleAttendance;
use App\Services\EmailNotificationService;
use Illuminate\Support\Facades\Log;

/**
 * LF-261 — a trainee who cannot attend a training and correctly justifies the
 * absence is automatically moved to the next training.
 *
 * "Next training" = the next future 'aula' schedule that covers the same module
 * as the missed day, in a DIFFERENT class (turma), so the trainee catches that
 * day's content in the following run of the academy. The trainee is enrolled in
 * that class and notified. Idempotent via the attendance's advanced_at marker.
 */
class AcademyAbsenceService
{
    /**
     * Process a single attendance record. Only a justified absence that has not
     * already been advanced triggers a move. Returns the schedule the trainee was
     * moved to, or null when nothing applies (present, unjustified, already moved,
     * or no next training available).
     */
    public function advanceJustifiedAbsentee(AcademyScheduleAttendance $attendance): ?AcademySchedule
    {
        if ($attendance->status !== 'absent' || !$attendance->justified) {
            return null;
        }

        // Already processed — never re-enroll on a subsequent attendance save.
        if ($attendance->advanced_at) {
            return null;
        }

        $missedSchedule = $attendance->schedule()->with('module')->first();
        if (!$missedSchedule || !$missedSchedule->module_id) {
            return null;
        }

        // Reference time: the missed session's start (per-day), falling back to the
        // schedule's denormalized start_time.
        $missedStart = $attendance->session()->first()?->start_time
            ?? $missedSchedule->start_time;

        $next = $this->findNextTraining($missedSchedule, $missedStart);
        if (!$next) {
            return null;
        }

        // Enroll the trainee into the next training's class (no-op if already there).
        if ($next->class_id) {
            AcademyClassEnrollment::firstOrCreate(
                [
                    'class_id' => $next->class_id,
                    'trainee_id' => $attendance->trainee_id,
                ],
                [
                    'enrollment_date' => now()->toDateString(),
                    'status' => 'enrolled',
                    'attendance_count' => 0,
                    'absences_count' => 0,
                ]
            );
        }

        $attendance->update([
            'advanced_at' => now(),
            'advanced_to_schedule_id' => $next->id,
        ]);

        $this->notifyTrainee($attendance, $missedSchedule, $next);

        return $next;
    }

    /**
     * The next future 'aula' for the same module, in a different class, ordered by
     * start time. Different class so the trainee genuinely moves to the next run
     * of the training rather than a later day of the one they just missed.
     */
    protected function findNextTraining(AcademySchedule $missedSchedule, $missedStart): ?AcademySchedule
    {
        return AcademySchedule::where('schedule_type', 'aula')
            ->where('module_id', $missedSchedule->module_id)
            ->where('id', '!=', $missedSchedule->id)
            ->when($missedSchedule->class_id, fn ($q) => $q->where('class_id', '!=', $missedSchedule->class_id))
            ->whereNotNull('class_id')
            ->whereNotIn('status', ['cancelled', 'completed'])
            ->where('start_time', '>', $missedStart)
            ->orderBy('start_time')
            ->first();
    }

    protected function notifyTrainee(AcademyScheduleAttendance $attendance, AcademySchedule $missed, AcademySchedule $next): void
    {
        $trainee = $attendance->trainee()->with('user')->first();
        if (!$trainee || !$trainee->user) {
            return;
        }

        try {
            EmailNotificationService::send('academy_absence_advanced', [
                'trainee_name' => $trainee->user->name,
                'trainee_user_id' => $trainee->user->id,
                'module_name' => $missed->module?->nome ?? 'N/A',
                'missed_title' => $missed->title,
                'next_title' => $next->title,
                'next_date' => optional($next->start_time)->format('d/m/Y H:i') ?? 'a agendar',
                'schedule_url' => route('academy.trainee.schedule'),
            ], $attendance, $trainee->user->email);
        } catch (\Throwable $e) {
            Log::warning('Falha ao notificar formando movido para a próxima formação: ' . $e->getMessage());
        }
    }
}
