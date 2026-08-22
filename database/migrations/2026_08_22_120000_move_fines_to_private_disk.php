<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * LF-100074 — relocate already-submitted FINEs to the private disk on deploy.
 *
 * The code change alone only protects FINEs uploaded from now on; the files
 * already sitting under storage/app/public/fines/ stay readable at
 * /storage/fines/... until they are moved. Doing it here means the hole closes
 * with the deploy instead of waiting for somebody to remember the command.
 *
 * The real work (and the idempotency) lives in fines:move-to-private, so it can
 * also be re-run by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            Artisan::call('fines:move-to-private');
            Log::info('LF-100074 fines:move-to-private', ['output' => Artisan::output()]);
        } catch (\Throwable $e) {
            // A file-move failure must not abort the schema migration and leave
            // the deploy half-applied — report it and let the command be re-run.
            Log::error('LF-100074 fines:move-to-private failed', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
        // Deliberately irreversible: moving the PDFs back onto the public disk
        // would re-open the leak this migration exists to close.
    }
};
