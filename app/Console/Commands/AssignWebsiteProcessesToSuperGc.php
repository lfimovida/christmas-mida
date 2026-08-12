<?php

namespace App\Console\Commands;

use App\Models\Proposal;
use App\Services\ProcessAssignmentService;
use Illuminate\Console\Command;

/**
 * One-off migration for the client rule of 2026-07-29: every credit process
 * that arrived through the public website form belongs to the Super Gestor(a)
 * de Crédito, who reassigns by hand when a specific process needs a different
 * GC. New submissions are assigned on arrival by FinanciamentoController; this
 * catches the ones already sitting unassigned from before the rule changed.
 *
 * Website submissions are identified by creator_id IS NULL — the public form is
 * the only flow that creates a credit process with no creator.
 *
 * Idempotent: only ever touches rows that are still NULL, so re-running it
 * cannot pull back a process the Super Gestor(a) has since delegated. Unlike
 * gc:assign-remaining-to-super, it writes the same audit-history line a live
 * submission gets, so the card shows when and why the owner changed instead of
 * the process silently appearing with one.
 */
class AssignWebsiteProcessesToSuperGc extends Command
{
    protected $signature = 'gc:assign-website-to-super
                            {--dry-run : Only report what would be assigned}';

    protected $description = 'Assign public-website credit processes still without a Gestor(a) de Crédito to the Super Gestor(a)';

    public function handle(): int
    {
        $super = ProcessAssignmentService::superCreditManager();

        if (!$super) {
            $this->error('Could not resolve the Super Gestor(a) de Crédito.');
            $this->line('The CreditManager role must exist and be held by exactly one user.');
            $this->line('Run: php artisan db:seed --class=RolesSeeder, then check the role assignments.');

            return self::FAILURE;
        }

        $pending = Proposal::where('business_sector_id', 2)
            ->whereNull('creator_id')
            ->whereNull('credit_manager_id')
            ->get();

        $alreadyHers = Proposal::where('business_sector_id', 2)
            ->whereNull('creator_id')
            ->where('credit_manager_id', $super->id)
            ->count();

        $this->info("Super Gestor(a) de Crédito: {$super->name} (id {$super->id})");
        $this->info("Website processes already hers: {$alreadyHers}");
        $this->info("Website processes to assign: {$pending->count()}");

        if ($pending->isEmpty()) {
            $this->info('Nothing to do.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            foreach ($pending as $proposal) {
                $this->line("  - #{$proposal->id} ({$proposal->number}) — {$proposal->stage}");
            }
            $this->warn("Dry run — no changes written. Re-run without --dry-run to assign {$pending->count()} process(es).");

            return self::SUCCESS;
        }

        $assigned = 0;
        foreach ($pending as $proposal) {
            $proposal->credit_manager_id = $super->id;
            $proposal->save();

            // Same audit line a live submission gets. Best-effort inside the
            // service, so a history failure never leaves the assignment half done.
            ProcessAssignmentService::recordWebsiteGcAssignment($proposal);
            $assigned++;
        }

        $this->info("Assigned {$assigned} website process(es) to {$super->name}.");

        return self::SUCCESS;
    }
}
