<?php

namespace App\Console\Commands;

use App\Models\Proposal;
use App\Services\ProcessAssignmentService;
use Illuminate\Console\Command;

/**
 * LF-148 rollout helper — second and last backfill step.
 *
 * Under the assignment model every credit process has a Gestor(a) de Crédito:
 * the Super Gestor(a) by default, or a GC when the process is delegated to her.
 * New processes get that on creation, but everything that already existed when
 * the column was introduced is still NULL, which the UI reads as "submitted
 * through the website and not triaged yet".
 *
 * This assigns every remaining unassigned credit process to the Super Gestor(a),
 * EXCEPT the ones that came in through the public form (creator_id IS NULL) —
 * those are genuinely awaiting her triage decision and must stay in the queue.
 *
 * ORDER MATTERS: run gc:backfill-assignments for each GC FIRST, otherwise the
 * Super Gestor(a) absorbs processes that should have been delegated. Idempotent
 * and re-runnable: it only ever touches rows that are still NULL.
 */
class AssignRemainingProcessesToSuperGc extends Command
{
    protected $signature = 'gc:assign-remaining-to-super
                            {--dry-run : Only report what would be assigned}
                            {--include-website : Also assign public-form submissions (NOT recommended — they are the triage queue)}';

    protected $description = 'Assign every still-unassigned credit process to the Super Gestor(a) de Crédito (run after gc:backfill-assignments)';

    public function handle(): int
    {
        $super = ProcessAssignmentService::superCreditManager();

        if (!$super) {
            $this->error('Could not resolve the Super Gestor(a) de Crédito.');
            $this->line('The CreditManager role must exist and be held by exactly one user.');
            $this->line('Run: php artisan db:seed --class=RolesSeeder, then check the role assignments.');
            return self::FAILURE;
        }

        $includeWebsite = (bool) $this->option('include-website');

        $query = Proposal::where('business_sector_id', 2)
            ->whereNull('credit_manager_id')
            ->when(!$includeWebsite, fn ($q) => $q->whereNotNull('creator_id'));

        $matching = (clone $query)->count();
        $websitePending = Proposal::where('business_sector_id', 2)
            ->whereNull('credit_manager_id')
            ->whereNull('creator_id')
            ->count();
        $alreadyHers = Proposal::where('business_sector_id', 2)
            ->where('credit_manager_id', $super->id)
            ->count();

        $this->info("Super Gestor(a) de Crédito: {$super->name} (id {$super->id})");
        $this->info("Already assigned to her: {$alreadyHers} process(es)");
        $this->info("Unassigned processes to backfill: {$matching}");

        if (!$includeWebsite) {
            $this->line("Left in the triage queue (from the public website): {$websitePending}");
        }

        if ($matching === 0) {
            $this->info('Nothing to do.');
            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->warn("Dry run — no changes written. Re-run without --dry-run to assign {$matching} process(es).");
            return self::SUCCESS;
        }

        $updated = $query->update(['credit_manager_id' => $super->id]);

        $this->info("Assigned {$updated} process(es) to {$super->name}.");
        $this->info('Total now assigned to her: ' . ($alreadyHers + $updated));

        return self::SUCCESS;
    }
}
