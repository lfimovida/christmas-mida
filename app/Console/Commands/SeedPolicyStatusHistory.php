<?php

namespace App\Console\Commands;

use App\Models\Policy;
use App\Models\PolicyStatusHistory;
use Illuminate\Console\Command;

class SeedPolicyStatusHistory extends Command
{
    protected $signature = 'policy:seed-status-history {--dry-run : Show what would be created without inserting}';
    protected $description = 'Seed policy_status_histories for existing policies (retroactive)';

    public function handle()
    {
        $dryRun = $this->option('dry-run');
        $policies = Policy::all();
        $activeCount = 0;
        $cancelledCount = 0;
        $skippedCount = 0;

        $this->info("Processing {$policies->count()} policies...");

        foreach ($policies as $policy) {
            // Skip if already has history
            if (PolicyStatusHistory::where('policy_id', $policy->id)->exists()) {
                $skippedCount++;
                continue;
            }

            // Every policy gets an initial 'active' entry at start_date
            if ($policy->start_date) {
                if (!$dryRun) {
                    PolicyStatusHistory::create([
                        'policy_id' => $policy->id,
                        'status' => 'active',
                        'effective_date' => $policy->start_date,
                        'notes' => 'Seeded from existing data',
                    ]);
                }
                $activeCount++;
            }

            // If cancelled, add a 'cancelled' entry
            if ($policy->cancel_date) {
                if (!$dryRun) {
                    PolicyStatusHistory::create([
                        'policy_id' => $policy->id,
                        'status' => 'cancelled',
                        'effective_date' => $policy->cancel_date,
                        'notes' => 'Seeded from existing cancel_date',
                    ]);
                }
                $cancelledCount++;
            }
        }

        $prefix = $dryRun ? '[DRY RUN] Would create' : 'Created';
        $this->info("{$prefix}: {$activeCount} active + {$cancelledCount} cancelled entries. Skipped: {$skippedCount} (already had history).");
    }
}
