<?php

namespace App\Console\Commands;

use App\Services\Mida\MidaFragmentStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Complete only previously authorised erasure plans after a lost connection. */
class ReconcileMidaErasures extends Command
{
    protected $signature = 'mida:reconcile-erasures {--limit=100 : Maximum pending processes per run (1-1000)} {--dry-run : Count pending processes without changing them}';

    protected $description = 'Recovers interrupted Mida erasures using their existing lifecycle plans';

    public function handle(MidaFragmentStore $store): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if ($limit === false) {
            $this->error('The limit must be an integer between 1 and 1000.');

            return self::INVALID;
        }
        // Recovery must see the committed source outcome, never a caller's
        // in-progress deletion. The scheduler invokes this outside transactions.
        $connection = DB::connection();
        if ($connection->transactionLevel() !== 0) {
            $this->error('Mida erasure recovery requires a connection without an active transaction.');

            return self::FAILURE;
        }

        $counts = ['pending' => 0, 'recovered' => 0, 'failed' => 0];
        // shortcut: failed low IDs consume the batch; add a durable cursor if retries starve later plans.
        $lastId = 0;
        do {
            // Read identifiers only: plans and source bytes never enter output.
            $ids = $connection->table('mida_process_lifecycles')->whereNotNull('pending_erasure')
                ->where('proposal_id', '>', $lastId)->orderBy('proposal_id')
                ->limit(min(100, $limit - $counts['pending']))->pluck('proposal_id');
            foreach ($ids as $id) {
                $lastId = (int) $id;
                $counts['pending']++;
                if ($this->option('dry-run')) {
                    continue;
                }
                try {
                    // The store acquires the existing lease and revalidates the
                    // stored plan/source. Never create a new purge plan here.
                    $store->reconcileErasure((int) $id);
                    if ($connection->table('mida_process_lifecycles')->where('proposal_id', $id)->whereNotNull('pending_erasure')->exists()) {
                        throw new \RuntimeException('Mida erasure remains pending.');
                    }
                    $counts['recovered']++;
                } catch (\Throwable) {
                    // Exceptions can contain SQL/bindings; keep them out of logs
                    // and console output. A live peer lease is retried next run.
                    $counts['failed']++;
                    $this->warn('Mida erasure still pending for process ID '.(int) $id.'.');
                }
            }
        } while ($ids->isNotEmpty() && $counts['pending'] < $limit);

        $this->info(sprintf('%sPending: %d; recovered: %d; retry: %d.', $this->option('dry-run') ? '[dry-run] ' : '', $counts['pending'], $counts['recovered'], $counts['failed']));

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
