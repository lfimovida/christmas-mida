<?php

namespace App\Console\Commands;

use App\Models\Proposal;
use App\Services\ProcessAssignmentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * LF-148 rollout helper — second and last backfill step.
 *
 * Under the assignment model credit_manager_id is NULL until somebody is
 * assigned; it does NOT implicitly belong to the Super Gestor(a) de Crédito.
 * Only processes created by a GC or by the Super Gestor(a) herself get one on
 * creation — everything else (CEO, DDJ, DE, consultant, public website form)
 * starts unassigned and lands in the "Por Atribuir" triage queue, as does every
 * process that already existed when the column was introduced.
 *
 * That pre-existing backlog would swamp the queue, so this hands it to the
 * Super Gestor(a) in one go instead of forcing her to triage it row by row. It
 * assigns every remaining unassigned credit process to her, EXCEPT the ones
 * that came in through the public form (creator_id IS NULL).
 *
 * NOTE (2026-07-29): website submissions now belong to the Super Gestor(a) too
 * — the client reversed the original rule, and they are assigned on arrival by
 * FinanciamentoController. This command still skips them by default because it
 * is a spent rollout artifact kept for reference; use the dedicated
 * `gc:assign-website-to-super`, which writes an audit-history row per process,
 * rather than the --include-website flag below, which does not.
 *
 * ORDER MATTERS: run gc:backfill-assignments for each GC FIRST, otherwise the
 * Super Gestor(a) absorbs processes that should have been delegated. Idempotent
 * and re-runnable: it only ever touches rows that are still NULL.
 */
class AssignRemainingProcessesToSuperGc extends Command
{
    protected $signature = 'gc:assign-remaining-to-super
                            {--dry-run : Only report what would be assigned}
                            {--include-website : Also assign public-form submissions (prefer gc:assign-website-to-super, which writes audit history)}';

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
            $this->line("Skipped (from the public website): {$websitePending} — assign with gc:assign-website-to-super");
        }

        if ($matching === 0) {
            $this->info('Nothing to do.');
            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->warn("Dry run — no changes written. Re-run without --dry-run to assign {$matching} process(es).");
            return self::SUCCESS;
        }

        // Bulk update on purpose: it skips Proposal::saving(), which would
        // re-sync pending_side off the stage and mint LFS numbers — not this
        // backfill's business. But the Eloquent builder still stamps updated_at,
        // so it is pinned to itself: the GC sorts and scans her list by that
        // column, and a backfill must not make every reassigned process read as
        // freshly modified. Same reasoning as Proposal::backfillMissingNumbers().
        $updated = $query->update([
            'credit_manager_id' => $super->id,
            'updated_at'        => DB::raw('updated_at'),
        ]);

        $this->info("Assigned {$updated} process(es) to {$super->name}.");
        $this->info('Total now assigned to her: ' . ($alreadyHers + $updated));

        return self::SUCCESS;
    }
}
