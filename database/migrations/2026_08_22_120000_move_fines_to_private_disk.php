<?php

use App\Models\BankFine;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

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
        // HIGH-3 (#187 review): this security migration must FAIL LOUDLY. The old
        // version discarded the command's exit code and swallowed throws into a log
        // line, so a partial move left FINEs public while the deploy reported
        // success — and streamFine's public-disk fallback made the app behave
        // identically whether the move worked or not, hiding the leak.
        $exitCode = Artisan::call('fines:move-to-private');
        $output = Artisan::output();
        Log::info('LF-100074 fines:move-to-private', ['exit' => $exitCode, 'output' => $output]);

        // Post-condition (the actual security guarantee): NO submitted FINE may
        // still resolve to a file on the public disk. Assert it directly rather than
        // trusting the exit code — if any remain, abort so the deploy fails and the
        // leak is closed before going live. The migration record is not written, so
        // the next deploy re-runs it (the command is idempotent).
        $stillPublic = 0;
        foreach (BankFine::whereNotNull('path')->cursor() as $fine) {
            if (Storage::disk('public')->exists($fine->path)) {
                $stillPublic++;
            }
        }
        if ($stillPublic > 0) {
            throw new \RuntimeException(
                "LF-100074: {$stillPublic} submitted FINE(s) still readable on the PUBLIC disk after "
                . "fines:move-to-private — aborting the migration so the deploy fails and the leak is "
                . "fixed before going live. Command output:\n{$output}"
            );
        }

        // Belt to that brace: a non-zero exit (a copy that failed, or a row whose
        // file is missing on both disks) is also a loud failure now, not a log line.
        if ($exitCode !== 0) {
            throw new \RuntimeException(
                "LF-100074: fines:move-to-private exited with code {$exitCode}. Aborting so the failure "
                . "is not silently swallowed. Command output:\n{$output}"
            );
        }
    }

    public function down(): void
    {
        // Deliberately irreversible: moving the PDFs back onto the public disk
        // would re-open the leak this migration exists to close.
    }
};
