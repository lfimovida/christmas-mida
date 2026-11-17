<?php

namespace App\Console\Commands;

use App\Services\Mida\MidaWriteGate;
use Illuminate\Console\Command;

/**
 * Retention of the Mida write-confirmation gate (mida_write_actions): expired,
 * unconsumed previews one day after expiry, and rows whose conversation or
 * user no longer exists. Stores only keyed hashes and ids.
 */
class PruneMidaWriteActions extends Command
{
    protected $signature = 'mida:prune-write-actions';

    protected $description = 'Delete expired Mida write previews and orphaned confirmation rows';

    public function handle(MidaWriteGate $gate): int
    {
        $this->info('Deleted '.$gate->prune().' Mida write-confirmation row(s).');

        return self::SUCCESS;
    }
}
