<?php

namespace App\Console\Commands;

use App\Http\Controllers\ProcessManagementController;
use App\Models\BankFine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * LF-100074 — move submitted FINEs off the public disk.
 *
 * Until now uploadFine (and, briefly, analyzeFine) stored FINE PDFs under
 * storage/app/public/fines/{proposal_id}/, which `storage:link` exposes at
 * /storage/fines/... — no authentication whatsoever. A FINE names the client
 * and states their loan amount, spread and instalment, so anyone holding or
 * guessing the URL read a full credit file. The app now stores and streams
 * them from the private disk; this command relocates what is already there.
 *
 * Idempotent: rows already on the private disk are skipped, so it is safe to
 * re-run (and safe to run before deploying the code — reads fall back to the
 * public disk during the window, and to the private disk afterwards).
 */
class MoveFinesToPrivateDisk extends Command
{
    protected $signature = 'fines:move-to-private
                            {--dry-run : List what would move without touching any file}';

    protected $description = 'Move submitted FINE PDFs from the public disk to the private disk (LF-100074)';

    public function handle(): int
    {
        $disk = ProcessManagementController::FINE_DISK;
        $dryRun = (bool) $this->option('dry-run');

        $moved = $skipped = $missing = 0;

        foreach (BankFine::whereNotNull('path')->cursor() as $fine) {
            if (Storage::disk($disk)->exists($fine->path)) {
                $skipped++;
                // A stale public copy of an already-migrated FINE is still a
                // leak — drop it.
                if (Storage::disk('public')->exists($fine->path) && ! $dryRun) {
                    Storage::disk('public')->delete($fine->path);
                }
                continue;
            }

            if (! Storage::disk('public')->exists($fine->path)) {
                $this->warn("FINE #{$fine->id}: file missing on both disks ({$fine->path})");
                $missing++;
                continue;
            }

            $this->line(($dryRun ? '[dry-run] ' : '') . "FINE #{$fine->id}: public -> {$disk} ({$fine->path})");

            if (! $dryRun) {
                // Copy-then-delete rather than a rename: the two disks can sit on
                // different filesystems, and a half-done move must not lose the PDF.
                Storage::disk($disk)->put($fine->path, Storage::disk('public')->get($fine->path));
                if (! Storage::disk($disk)->exists($fine->path)) {
                    $this->error("FINE #{$fine->id}: copy failed, leaving the public file in place");
                    continue;
                }
                $this->harden($fine->path);
                Storage::disk('public')->delete($fine->path);
            }

            $moved++;
        }

        // BankFine::path is relative to whichever disk holds it, so nothing to
        // repoint — but the emptied public directories (and the symlinked copies
        // they expose) must go, or the old URLs keep resolving to leftovers.
        if (! $dryRun) {
            $this->pruneEmptyPublicFineDirs();
        }

        $this->info("FINEs moved: {$moved} | already private: {$skipped} | missing: {$missing}");

        return $missing > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Lock a freshly moved FINE down, and hand it to the user the web server
     * runs as.
     *
     * Deploys run this command from a migration, and docker/entrypoint.sh runs
     * artisan as ROOT while apache serves as www-data. The private disk is
     * visibility=private, so a root-owned 0600 PDF is one the application cannot
     * read back: every migrated FINE would 404 straight after a migration that
     * reported success. The entrypoint re-applies ownership after the artisan
     * block for exactly this reason; this is the belt to that pair of braces,
     * and it keeps the command safe when run by hand as root. The owner is
     * copied from the disk root rather than hardcoded.
     */
    private function harden(string $path): void
    {
        $disk = Storage::disk(ProcessManagementController::FINE_DISK);
        $full = $disk->path($path);

        @chmod($full, 0600);

        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }

        $root = $disk->path('');
        $owner = @fileowner($root);
        $group = @filegroup($root);

        if ($owner !== false && $owner !== 0) {
            @chown($full, $owner);
        }
        if ($group !== false && $group !== 0) {
            @chgrp($full, $group);
        }
    }

    /**
     * Remove storage/app/public/fines/** once emptied. Anything still holding a
     * file is left alone and reported, so an orphan (a FINE whose row was
     * deleted without its file) is never silently discarded.
     */
    private function pruneEmptyPublicFineDirs(): void
    {
        $public = Storage::disk('public');

        if (! $public->exists('fines')) {
            return;
        }

        foreach ($public->directories('fines') as $dir) {
            $left = $public->files($dir);
            if (empty($left)) {
                $public->deleteDirectory($dir);
                continue;
            }
            $this->warn(sprintf(
                'public/%s still holds %d unreferenced file(s) — left in place for manual review',
                $dir,
                count($left)
            ));
        }

        if (empty($public->directories('fines')) && empty($public->files('fines'))) {
            $public->deleteDirectory('fines');
            $this->info('Removed the now-empty public fines/ directory.');
        }
    }
}
