<?php

namespace App\Console\Commands;

use App\Models\AcademyTrainee;
use Illuminate\Console\Command;

class BackfillCompletedTrainees extends Command
{
    protected $signature = 'academy:backfill-completed-trainees {--dry-run : Preview changes without writing}';

    protected $description = 'Close stale AcademyTrainee records for users whose role was manually changed away from Trainee to a valid post-Trainee role.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $trainees = AcademyTrainee::with(['user.roles', 'candidate'])
            ->whereIn('status', ['registered', 'in_training'])
            ->get();

        if ($trainees->isEmpty()) {
            $this->info('No pending AcademyTrainee records to review.');
            return self::SUCCESS;
        }

        $this->info("Reviewing {$trainees->count()} AcademyTrainee record(s) in status registered/in_training." . ($dryRun ? ' [DRY RUN]' : ''));
        $this->newLine();

        $marked = 0;
        $skippedActive = 0;
        $skippedNoUser = 0;
        $skippedAnomalous = [];

        foreach ($trainees as $trainee) {
            $user = $trainee->user;
            if (!$user) {
                $skippedNoUser++;
                $this->line("  [SKIP] Trainee #{$trainee->id} — user missing.");
                continue;
            }

            $roleNames = $user->roles->pluck('name')->all();
            $label = $user->name ?: $user->email ?: "user #{$user->id}";

            if (in_array('Trainee', $roleNames, true)) {
                $skippedActive++;
                $this->line("  [SKIP] {$label} — still has Trainee role (active formando).");
                continue;
            }

            $matching = array_values(array_intersect($roleNames, AcademyTrainee::POST_TRAINEE_ROLES));
            if (empty($matching)) {
                $skippedAnomalous[] = "{$label} — current role(s): " . (empty($roleNames) ? '(none)' : implode(', ', $roleNames));
                continue;
            }

            $this->line("  [MARK] {$label} — role {$matching[0]} → marking AcademyTrainee #{$trainee->id} as completed.");
            if (!$dryRun) {
                $trainee->markCompletedDueToRoleChange();
            }
            $marked++;
        }

        $this->newLine();
        $this->info('Summary:');
        $this->info("  Marked completed: {$marked}");
        $this->info("  Skipped (still active Trainee): {$skippedActive}");
        $this->info("  Skipped (user missing): {$skippedNoUser}");
        $this->info("  Skipped (anomalous role — needs human review): " . count($skippedAnomalous));

        if (!empty($skippedAnomalous)) {
            $this->newLine();
            $this->warn('Anomalous records (left untouched):');
            foreach ($skippedAnomalous as $line) {
                $this->line("  - {$line}");
            }
        }

        if ($dryRun) {
            $this->newLine();
            $this->comment('Dry run — no changes were written. Re-run without --dry-run to apply.');
        }

        return self::SUCCESS;
    }
}
