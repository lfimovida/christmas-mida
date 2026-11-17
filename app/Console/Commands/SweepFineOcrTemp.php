<?php

namespace App\Console\Commands;

use App\Services\Fine\FineOcr;
use Illuminate\Console\Command;

/**
 * #691 F5: the OCR/FINE temp directories (pages of client documents, CC
 * included) a crashed run left behind. FineOcr::sweepStale() also runs at the
 * start of every OCR, but a box where no OCR runs again would keep them; this
 * sweeps them on its own, hourly (routes/console.php). Only paths, no content.
 */
class SweepFineOcrTemp extends Command
{
    protected $signature = 'fine:sweep-ocr-temp';

    protected $description = 'Delete OCR/FINE temp directories older than one hour left by crashed runs';

    public function handle(): int
    {
        try {
            FineOcr::tmpDir();
        } catch (\RuntimeException) {
            // Logged by tmpDir(); the OCR refuses too, so nothing new lands anywhere.
            $this->error('OCR temp dir unavailable.');

            return self::FAILURE;
        }

        $this->info('Removed '.FineOcr::sweepStale().' stale OCR temp director(ies).');

        return self::SUCCESS;
    }
}
