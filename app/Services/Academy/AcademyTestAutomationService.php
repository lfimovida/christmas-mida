<?php

namespace App\Services\Academy;

use App\Models\AcademyClassEnrollment;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademySchedule;
use App\Models\Document;
use App\Services\EmailNotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * LF-258 — Academia test automation.
 *
 * Two halves of the same card:
 *  1) Auto-send the evaluation test as soon as a training session (aula) ends.
 *     Previously the tests were only assigned when a director manually pressed
 *     "concluir". autoSendTestsForEndedSessions() runs from the scheduler and
 *     does the same thing automatically once the day's last session is over.
 *  2) Once the trainee fills in that day's test, issue the day's document — the
 *     document attached to the training schedule (documento referente ao dia).
 *
 * The service is Auth-independent so it can run from a console command; the
 * acting user (when there is one) is passed in as $assignedBy.
 */
class AcademyTestAutomationService
{
    /**
     * Scan for 'aula' schedules whose training has ended and that are not yet
     * completed/cancelled, mark them completed and auto-assign their module's
     * tests. Returns the number of schedules processed. Idempotent: an already
     * completed schedule is skipped, and assignModuleQuizzes de-dupes per class.
     */
    public function autoSendTestsForEndedSessions(?Carbon $now = null): int
    {
        $now = $now ?? now();

        $due = AcademySchedule::query()
            ->where('schedule_type', 'aula')
            ->whereNotNull('class_id')
            ->whereNotNull('module_id')
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->where(function ($q) use ($now) {
                // Training has ended: prefer the denormalized latest end_time,
                // fall back to start_time when no end was recorded.
                $q->where('end_time', '<=', $now)
                    ->orWhere(function ($q2) use ($now) {
                        $q2->whereNull('end_time')->where('start_time', '<=', $now);
                    });
            })
            ->get();

        $processed = 0;

        foreach ($due as $schedule) {
            try {
                $schedule->update(['status' => AcademySchedule::STATUS_COMPLETED]);
                $this->assignModuleQuizzes($schedule);
                $processed++;
            } catch (\Throwable $e) {
                Log::error('Auto-send de teste da academia falhou', [
                    'schedule_id' => $schedule->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $processed;
    }

    /**
     * Assign every active quiz for the schedule's module to the schedule's class
     * and notify the enrolled trainees. Skips a quiz already assigned to the
     * class (so repeat calls / re-completions never double-assign).
     *
     * Returns the number of new class assignments created.
     */
    public function assignModuleQuizzes(AcademySchedule $schedule, ?int $assignedBy = null): int
    {
        if ($schedule->schedule_type !== 'aula' || !$schedule->class_id || !$schedule->module_id) {
            return 0;
        }

        // Eager-load module: strict lazy-loading is on outside production.
        $schedule->loadMissing('module');

        $quizzes = AcademyQuiz::where('module_id', $schedule->module_id)
            ->where('is_active', true)
            ->get();

        if ($quizzes->isEmpty()) {
            Log::info('Nenhum teste encontrado para o módulo', ['module_id' => $schedule->module_id]);
            return 0;
        }

        $enrollments = AcademyClassEnrollment::where('class_id', $schedule->class_id)
            ->where('status', 'enrolled')
            ->with('trainee.user')
            ->get();

        $assignmentsCreated = 0;

        foreach ($quizzes as $quiz) {
            $existingClassAssignment = AcademyQuizAssignment::where('quiz_id', $quiz->id)
                ->where('class_id', $schedule->class_id)
                ->exists();

            if ($existingClassAssignment) {
                continue;
            }

            AcademyQuizAssignment::create([
                'quiz_id' => $quiz->id,
                'class_id' => $schedule->class_id,
                'trainee_id' => null,
                'assigned_by' => $assignedBy,
                'available_from' => now(),
                'available_until' => null,
            ]);
            $assignmentsCreated++;

            foreach ($enrollments as $enrollment) {
                if (!$enrollment->trainee || !$enrollment->trainee->user) {
                    continue;
                }

                try {
                    EmailNotificationService::send('quiz_available', [
                        'trainee_name' => $enrollment->trainee->user->name,
                        'quiz_title' => $quiz->titulo,
                        'quiz_description' => $quiz->descricao,
                        'module_name' => $schedule->module?->nome ?? 'N/A',
                        'available_from' => now()->format('d/m/Y'),
                        'available_until' => 'Sem prazo',
                        'quiz_url' => route('academy.trainee.quizzes'),
                    ], null, $enrollment->trainee->user->email);
                } catch (\Throwable $e) {
                    Log::warning('Falha ao notificar teste disponível: ' . $e->getMessage());
                }
            }
        }

        return $assignmentsCreated;
    }

    /**
     * LF-258 (2nd half) — issue the day's document to the trainee once the test
     * for that day is completed. Resolves the training schedule (aula) for the
     * quiz's module in the trainee's class; if it carries a document, the trainee
     * is notified with a link to it. Returns the issued Document or null.
     */
    public function issueDayDocument(AcademyQuizAttempt $attempt): ?Document
    {
        $attempt->loadMissing(['quiz.module', 'trainee.user', 'enrollment']);

        $trainee = $attempt->trainee;
        if (!$trainee || !$trainee->user) {
            return null;
        }

        $moduleId = $attempt->quiz?->module_id;
        if (!$moduleId) {
            return null;
        }

        // The class the attempt belongs to (from the enrollment); fall back to the
        // trainee's active enrolled classes so a direct (class-less) attempt still resolves.
        $classIds = $attempt->enrollment
            ? [$attempt->enrollment->class_id]
            : AcademyClassEnrollment::where('trainee_id', $trainee->id)
                ->where('status', 'enrolled')
                ->pluck('class_id')
                ->all();

        if (empty($classIds)) {
            return null;
        }

        $schedule = AcademySchedule::where('schedule_type', 'aula')
            ->where('module_id', $moduleId)
            ->whereIn('class_id', $classIds)
            ->whereNotNull('document_id')
            ->orderByDesc('start_time')
            ->with(['document', 'module'])
            ->first();

        $document = $schedule?->document;
        if (!$document) {
            return null;
        }

        try {
            EmailNotificationService::send('academy_day_document_issued', [
                'trainee_name' => $trainee->user->name,
                'trainee_user_id' => $trainee->user->id,
                'document_name' => $document->name ?? 'Documento da formação',
                'module_name' => $attempt->quiz?->module?->nome
                    ?? $schedule->module?->nome
                    ?? 'N/A',
                'document_url' => route('academy.trainee.documents'),
                'date' => now()->format('d/m/Y'),
            ], $attempt, $trainee->user->email);
        } catch (\Throwable $e) {
            Log::warning('Falha ao emitir documento do dia ao formando: ' . $e->getMessage());
        }

        return $document;
    }
}
