<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * LF-100089 — relocate already-uploaded documents to the private disk on deploy.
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
            $exit = Artisan::call('documents:move-to-private');
            $output = Artisan::output();

            // The command returns FAILURE precisely when files are STILL on the
            // public disk. Swallowing that at info level would mean a green
            // deploy, a log line nobody reads, and client documents left
            // web-served indefinitely — while the migration records as applied
            // and never re-runs. Log::error reaches GlitchTip; Log::info does not.
            if ($exit !== 0) {
                Log::error('LF-100089 documents:move-to-private FAILED — files may still be on the public disk', [
                    'exit_code' => $exit,
                    'output' => $output,
                ]);
            } else {
                Log::info('LF-100089 documents:move-to-private', ['output' => $output]);
            }
        } catch (\Throwable $e) {
            // A file-move failure must not abort the schema migration and leave
            // the deploy half-applied — report it and let the command be re-run.
            Log::error('LF-100089 documents:move-to-private failed', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
        // Deliberately irreversible: moving the documents back onto the public
        // disk would re-open the leak this migration exists to close.
    }
};
