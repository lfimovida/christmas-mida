<?php

namespace App\Console\Commands;

use App\Models\Policy;
use App\Models\PolicyStatusHistory;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * LF-150/LF-151 — reconstruct a minimal cancellation timeline for legacy data.
 *
 * The reactivation compensation and wallet catch-up treat PolicyStatusHistory
 * as the authoritative cancel/reactivate timeline. Policies imported before that
 * history existed carry only a cancel_date and no 'cancelled' row. This one-shot
 * backfill writes a single synthetic 'cancelled' row (effective_date =
 * cancel_date) for each such policy. Where RVS can reconstruct no more than that
 * one known date, that row IS the timeline — accepted by design.
 */
class BackfillPolicyStatusHistory extends Command
{
    protected $signature = 'policies:backfill-status-history {--dry-run : Report what would be written, change nothing}';

    protected $description = 'Backfill a synthetic cancelled PolicyStatusHistory row for cancelled policies missing one';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $policies = Policy::whereNotNull('cancel_date')
            ->whereDoesntHave('statusHistory', fn ($q) => $q->where('status', 'cancelled'))
            ->get(['id', 'number', 'cancel_date']);

        if ($policies->isEmpty()) {
            $this->info('Nothing to backfill — every cancelled policy already has a cancelled history row.');
            return 0;
        }

        $this->info(($dryRun ? '[DRY RUN] ' : '') . "Backfilling {$policies->count()} cancelled policy/ies without a cancelled history row...");

        $written = 0;
        foreach ($policies as $policy) {
            $this->line("  {$policy->number} — cancel_date {$policy->cancel_date}");
            if ($dryRun) {
                continue;
            }

            PolicyStatusHistory::create([
                'policy_id' => $policy->id,
                'status' => 'cancelled',
                'effective_date' => Carbon::parse($policy->cancel_date)->toDateString(),
                'changed_by' => null,
                'notes' => 'Anulação registada retroativamente — histórico reconstruído',
            ]);
            $written++;
        }

        $this->info($dryRun ? 'Dry run complete. No rows written.' : "Backfill complete. {$written} history row(s) written.");

        return 0;
    }
}
