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
 * "Next training" = the next FUTURE 'aula' schedule that covers the same module
 * as the missed day, in a DIFFERENT class (turma), so the trainee catches that
 * day's content in the following run of the academy. The trainee is enrolled in
 * that class and notified. Idempotent via the attendance's advanced_at marker.
 *
 * A correction path is provided: if an attendance that had been advanced is
 * later flipped to present / unjustified, reverseAdvance() undoes the move.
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

        // Enroll the trainee into the next training's class. updateOrCreate so a
        // previously 'dropped' enrollment is reactivated rather than left dropped
        // while we tell the trainee they moved (LF-261/M1).
        if ($next->class_id) {
            AcademyClassEnrollment::updateOrCreate(
                [
                    'class_id' => $next->class_id,
                    'trainee_id' => $attendance->trainee_id,
                ],
                [
                    'status' => 'enrolled',
                    'enrollment_date' => now()->toDateString(),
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
     * LF-261/M2 — correction path. When an attendance that WAS advanced is no
     * longer a justified absence (flipped to present or unjustified), undo the
     * move: drop the auto-created enrollment in the target turma (only if the
     * trainee never actually participated there) and clear the advance markers.
     * Returns true when an advance was reversed.
     */
    public function reverseAdvance(AcademyScheduleAttendance $attendance): bool
    {
        // Nothing to undo, or it is still a justified absence → leave as-is.
        if (!$attendance->advanced_at || !$attendance->advanced_to_schedule_id) {
            return false;
        }
        if ($attendance->status === 'absent' && $attendance->justified) {
            return false;
        }

        $target = AcademySchedule::find($attendance->advanced_to_schedule_id);
        if ($target && $target->class_id) {
            $enrollment = AcademyClassEnrollment::where('class_id', $target->class_id)
                ->where('trainee_id', $attendance->trainee_id)
                ->first();

            // Only remove it if the trainee has not participated in that turma
            // (no attendance recorded, no quiz attempt tied to that enrollment).
            if ($enrollment) {
                $participated = AcademyScheduleAttendance::where('trainee_id', $attendance->trainee_id)
                        ->whereHas('schedule', fn ($q) => $q->where('class_id', $target->class_id))
                        ->exists()
                    || $enrollment->quizAttempts()->exists();

                if (!$participated) {
                    // LF-100440 — sem apagar inscrições: fica «desistiu».
                    $enrollment->update(['status' => AcademyClassEnrollment::STATUS_DROPPED]);
                }
            }
        }

        $attendance->update([
            'advanced_at' => null,
            'advanced_to_schedule_id' => null,
        ]);

        return true;
    }

    /**
     * The next future 'aula' for the same module, in a different class, ordered by
     * start time. Uses max(missed start, now) as the lower bound so an absence
     * recorded late never advances the trainee into a training already in the
     * past (LF-261/H4).
     */
    protected function findNextTraining(AcademySchedule $missedSchedule, $missedStart): ?AcademySchedule
    {
        $lowerBound = $missedStart;
        $now = now();
        if ($now->greaterThan($lowerBound)) {
            $lowerBound = $now;
        }

        return AcademySchedule::where('schedule_type', 'aula')
            ->where('module_id', $missedSchedule->module_id)
            ->where('id', '!=', $missedSchedule->id)
            ->when($missedSchedule->class_id, fn ($q) => $q->where('class_id', '!=', $missedSchedule->class_id))
            ->whereNotNull('class_id')
            ->whereNotIn('status', ['cancelled', 'completed'])
            ->where('start_time', '>', $lowerBound)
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
                'schedule_url' => \App\Support\AppUrl::route('academy.trainee.schedule'),
            ], $attendance, $trainee->user->email);
        } catch (\Throwable $e) {
            Log::warning('Falha ao notificar formando movido para a próxima formação: ' . $e->getMessage());
        }
    }
}
