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
 *     does the same thing automatically once the day's last session is over —
 *     but only within a BOUNDED time window so the first run after a deploy
 *     never sweeps the historic backlog (blast-radius guard, LF-258/B3).
 *  2) Once the trainee fills in that day's test, issue the day's document — the
 *     document attached to the training schedule (documento referente ao dia),
 *     ATTACHED to the trainee (document_user) and emailed to them.
 *
 * The service is Auth-independent so it can run from a console command; the
 * acting user (when there is one) is passed in as $assignedBy.
 */
class AcademyTestAutomationService
{
    /**
     * Build the query of 'aula' schedules that are due for auto-completion:
     * training has ended (a concrete end_time inside the [floor, now] window),
     * not yet completed/cancelled, and NOT on a cancelled turma.
     *
     * A concrete end_time is required (LF-258/H1): a NULL end_time used to make a
     * schedule "end" the instant it started, sending the test mid-class.
     */
    protected function dueQuery(Carbon $now, Carbon $floor)
    {
        return AcademySchedule::query()
            ->where('schedule_type', 'aula')
            ->whereNotNull('class_id')
            ->whereNotNull('module_id')
            ->whereNotNull('end_time')
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->where('end_time', '<=', $now)
            ->where('end_time', '>=', $floor)
            // Never auto-complete / send for a cancelled turma (LF-258/H3).
            ->whereHas('academyClass', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->orderBy('end_time');
    }

    /**
     * Resolve the lower time bound. Uses the larger (later) of the configured
     * lookback window and the optional absolute floor / caller-supplied $since,
     * so both act as a safety net — whichever excludes more history wins.
     */
    protected function resolveFloor(Carbon $now, ?Carbon $since): Carbon
    {
        $lookbackHours = max(1, (int) config('academy.auto_send_lookback_hours', 48));
        $floor = $now->copy()->subHours($lookbackHours);

        $absolute = config('academy.auto_send_floor');
        if ($absolute) {
            try {
                $abs = Carbon::parse($absolute);
                if ($abs->greaterThan($floor)) {
                    $floor = $abs;
                }
            } catch (\Throwable $e) {
                Log::warning('academy.auto_send_floor inválido, ignorado: ' . $e->getMessage());
            }
        }

        if ($since && $since->greaterThan($floor)) {
            $floor = $since;
        }

        return $floor;
    }

    /**
     * Scan for ended 'aula' schedules and, for each, assign the module's tests
     * and then mark it completed. Assignment happens BEFORE the status write
     * (LF-258/H2) so a failure leaves the schedule un-completed and it is retried
     * next run instead of being silently lost. Returns the number processed.
     *
     * $dryRun lists what WOULD be processed without any side effect — intended
     * for the first post-deploy run.
     */
    public function autoSendTestsForEndedSessions(?Carbon $now = null, ?Carbon $since = null, bool $dryRun = false): int
    {
        $now = $now ? $now->copy() : now();
        $floor = $this->resolveFloor($now, $since);

        $due = $this->dueQuery($now, $floor)->get();

        if ($dryRun) {
            foreach ($due as $schedule) {
                Log::info('[dry-run] auto-send elegível', [
                    'schedule_id' => $schedule->id,
                    'class_id' => $schedule->class_id,
                    'module_id' => $schedule->module_id,
                    'end_time' => (string) $schedule->end_time,
                ]);
            }
            return $due->count();
        }

        $processed = 0;

        foreach ($due as $schedule) {
            try {
                // Assign FIRST, complete LAST (H2): if the assignment throws, the
                // schedule stays not-completed and is picked up again next run.
                $this->assignModuleQuizzes($schedule);
                $schedule->update(['status' => AcademySchedule::STATUS_COMPLETED]);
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
     * class (so repeat calls / re-completions never double-assign). Only
     * 'enrolled' trainees are targeted — 'dropped' enrollments are excluded.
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
                        'quiz_url' => \App\Support\AppUrl::route('academy.trainee.quizzes'),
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
     * quiz's module in the trainee's class whose day is the one just taken, then:
     *   - ATTACHES the document to the trainee (document_user) so it actually
     *     shows up under "Meus Documentos" (this is also the once-only guard:
     *     an already-attached document is not re-issued / re-emailed), and
     *   - emails the trainee a link to it.
     * Returns the issued Document or null.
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

        // Resolve THE day just taken (LF-258/M5): the most recent aula of this
        // module+class whose day has already happened relative to when the test
        // was completed — never a future day of a multi-day module.
        $reference = $attempt->completed_at ?? now();

        $schedule = AcademySchedule::where('schedule_type', 'aula')
            ->where('module_id', $moduleId)
            ->whereIn('class_id', $classIds)
            ->whereNotNull('document_id')
            ->where('start_time', '<=', $reference)
            ->orderByDesc('start_time')
            ->with(['document', 'module'])
            ->first();

        $document = $schedule?->document;
        // LF-101009 — only Academy library material is ever handed out: a row
        // saved before the schedule form checked it could point at a client's
        // process file, and attaching it here would open it to the trainee
        // through DocumentsController (assignedUsers).
        if (!$document || !$document->academy_specific || $document->candidate_id !== null) {
            if ($document) {
                Log::warning('LF-101009: day document is not Academy material, not issued', ['schedule_id' => $schedule->id, 'document_id' => $document->id]);
            }

            return null;
        }

        // Once-only guard: if the trainee already has this document, do nothing
        // (no duplicate attach, no duplicate email).
        $alreadyIssued = $document->assignedUsers()
            ->where('users.id', $trainee->user->id)
            ->exists();
        if ($alreadyIssued) {
            return $document;
        }

        // Actually deliver it: attach to the trainee so it lists under Meus Documentos.
        $document->assignedUsers()->syncWithoutDetaching([$trainee->user->id]);

        try {
            EmailNotificationService::send('academy_day_document_issued', [
                'trainee_name' => $trainee->user->name,
                'trainee_user_id' => $trainee->user->id,
                'document_name' => $document->name ?? 'Documento da formação',
                'module_name' => $attempt->quiz?->module?->nome
                    ?? $schedule->module?->nome
                    ?? 'N/A',
                'document_url' => \App\Support\AppUrl::route('academy.trainee.documents'),
                'date' => now()->format('d/m/Y'),
            ], $attempt, $trainee->user->email);
        } catch (\Throwable $e) {
            Log::warning('Falha ao emitir documento do dia ao formando: ' . $e->getMessage());
        }

        return $document;
    }
}
