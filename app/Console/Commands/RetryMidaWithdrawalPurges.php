<?php

namespace App\Console\Commands;

use App\Services\Mida\MidaFragmentStore;
use Illuminate\Console\Command;

class RetryMidaWithdrawalPurges extends Command
{
    protected $signature = 'mida:retry-withdrawal-purges {--limit=25 : Maximum processes per run (1-100)}';

    protected $description = 'Retry durable MIDA cleanup after accepted consent withdrawals, including when MIDA is disabled.';

    public function handle(MidaFragmentStore $store): int
    {
        $completed = 0;
        $pending = 0;
        foreach ($store->pendingWithdrawalIds((int) $this->option('limit')) as $id) {
            if ($store->retryWithdrawalPurge($id)) {
                $completed++;
            } else {
                $pending++;
            }
        }
        $this->info("MIDA withdrawal cleanup: {$completed} completed, {$pending} pending.");

        return $pending === 0 ? self::SUCCESS : self::FAILURE;
    }
}
