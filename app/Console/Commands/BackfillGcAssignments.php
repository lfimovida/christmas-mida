<?php

namespace App\Console\Commands;

use App\Models\Proposal;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * LF-148 rollout helper — one-off (but idempotent) backfill of the new
 * assignment-based Gestor(a) de Crédito model.
 *
 * Assigns every credit process (business_sector_id = 2) whose creator or
 * responsible sits inside the given GC's supervisor-chain structure
 * (getTeamMembers subtree, the GC herself included) to that GC — but ONLY
 * where credit_manager_id is still NULL, so re-running never overwrites a
 * manual (re)assignment made in the meantime.
 *
 * Run once per GC during rollout, BEFORE the supervisor links are unwound
 * back to the commercial chain (the subtree is the last trace of the old
 * structure-based model).
 */
class BackfillGcAssignments extends Command
{
    protected $signature = 'gc:backfill-assignments
                            {gcUserId : ID of the Gestor(a) de Crédito (CreditTeamManager) user}
                            {--dry-run : Only report what would be assigned}';

    protected $description = 'Assign credit_manager_id on unassigned credit processes created/assigned inside a GC\'s structure subtree';

    public function handle(): int
    {
        $gc = User::find($this->argument('gcUserId'));

        if (!$gc) {
            $this->error("User {$this->argument('gcUserId')} not found.");
            return self::FAILURE;
        }

        if (!$gc->hasRole('CreditTeamManager')) {
            $this->error("User {$gc->id} ({$gc->name}) is not a CreditTeamManager — refusing to backfill.");
            return self::FAILURE;
        }

        // Subtree = the GC herself + everyone under her via the (legacy)
        // supervisor chain. This intentionally reads the CURRENT chain: the
        // backfill must run before the supervisor links are unwound.
        $subtreeIds = $gc->getTeamMembers()->pluck('id')->push($gc->id)->unique()->values();

        $query = Proposal::where('business_sector_id', 2)
            ->whereNull('credit_manager_id')
            ->where(function ($q) use ($subtreeIds) {
                $q->whereIn('creator_id', $subtreeIds)
                  ->orWhereIn('assigned_id', $subtreeIds);
            });

        $matching = (clone $query)->count();
        $alreadyAssigned = Proposal::where('business_sector_id', 2)
            ->where('credit_manager_id', $gc->id)
            ->count();

        $this->info("GC: {$gc->name} (id {$gc->id})");
        $this->info('Structure subtree: ' . $subtreeIds->count() . ' user(s) (GC included)');
        $this->info("Already assigned to this GC: {$alreadyAssigned} process(es)");
        $this->info("Unassigned processes in subtree: {$matching}");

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
            'credit_manager_id' => $gc->id,
            'updated_at'        => DB::raw('updated_at'),
        ]);

        $this->info("Assigned {$updated} process(es) to {$gc->name}.");
        $this->info('Total now assigned to this GC: ' . ($alreadyAssigned + $updated));

        return self::SUCCESS;
    }
}
