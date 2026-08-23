<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * LF-100075 — relocate already-uploaded documents to the private disk on deploy.
 *
 * The code change alone only protects documents uploaded from now on; everything
 * already under storage/app/public/ stays readable at /storage/... until it is
 * moved. Doing it here means the hole closes with the deploy instead of waiting
 * for somebody to remember the command.
 *
 * The real work (and the idempotency) lives in documents:move-to-private, so it
 * can also be re-run by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            Artisan::call('documents:move-to-private');
            Log::info('LF-100075 documents:move-to-private', ['output' => Artisan::output()]);
        } catch (\Throwable $e) {
            // A file-move failure must not abort the schema migration and leave
            // the deploy half-applied — report it and let the command be re-run.
            Log::error('LF-100075 documents:move-to-private failed', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
        // Deliberately irreversible: moving the documents back onto the public
        // disk would re-open the leak this migration exists to close.
    }
};
