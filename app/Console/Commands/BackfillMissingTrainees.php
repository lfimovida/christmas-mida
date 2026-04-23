<?php

namespace App\Console\Commands;

use App\Models\AcademyTrainee;
use App\Models\User;
use Illuminate\Console\Command;

class BackfillMissingTrainees extends Command
{
    protected $signature = 'academy:backfill-missing-trainees {--dry-run : Preview changes without writing}';

    protected $description = 'Create missing AcademyTrainee/AcademyCandidate records for users that carry the Trainee role but were never set up through the normal candidate registration flow.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $users = User::role('Trainee')->get();

        if ($users->isEmpty()) {
            $this->info('No users with the Trainee role.');
            return self::SUCCESS;
        }

        $this->info("Reviewing {$users->count()} user(s) with the Trainee role." . ($dryRun ? ' [DRY RUN]' : ''));
        $this->newLine();

        $created = 0;
        $reopened = 0;
        $alreadyOk = 0;

        foreach ($users as $user) {
            $label = $user->name ?: $user->email ?: "user #{$user->id}";
            $existing = AcademyTrainee::where('user_id', $user->id)->first();

            if ($existing && in_array($existing->status, ['registered', 'in_training'], true)) {
                $alreadyOk++;
                $this->line("  [OK]   {$label} — AcademyTrainee #{$existing->id} already {$existing->status}.");
                continue;
            }

            if ($existing) {
                $this->line("  [REOPEN] {$label} — AcademyTrainee #{$existing->id} was {$existing->status}, reopening as registered.");
                if (!$dryRun) {
                    AcademyTrainee::ensureRecordFor($user);
                }
                $reopened++;
                continue;
            }

            $this->line("  [CREATE] {$label} — no AcademyTrainee record, will create candidate + trainee.");
            if (!$dryRun) {
                AcademyTrainee::ensureRecordFor($user);
            }
            $created++;
        }

        $this->newLine();
        $this->info('Summary:');
        $this->info("  Already consistent: {$alreadyOk}");
        $this->info("  Reopened (completed/failed → registered): {$reopened}");
        $this->info("  Newly created (candidate + trainee): {$created}");

        if ($dryRun) {
            $this->newLine();
            $this->comment('Dry run — no changes were written. Re-run without --dry-run to apply.');
        }

        return self::SUCCESS;
    }
}
