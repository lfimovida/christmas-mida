<?php

namespace App\Console\Commands;

use App\Http\Controllers\ProcessManagementController;
use App\Models\BankFine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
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

    /**
     * MariaDB advisory lock name (#191 review, BLOCKER-2). `app` and `scheduler`
     * build from the same image and both run `artisan migrate --force` from the
     * entrypoint against the same DB and the same storage volume, so this
     * command runs TWICE, concurrently. The loop is row-driven, so it cannot
     * destroy data the way an unguarded orphan sweep can — but one runner can
     * delete the public original between the other's exists() and its get(),
     * which throws out of an uncaught `Storage::get()` and aborts the deploy.
     *
     * Waited-for, not skipped: 2026_08_22_120000 asserts afterwards that NO FINE
     * is still public and throws if any is. A runner that skipped would run that
     * assertion while the other runner was still halfway through, and fail the
     * deploy over work that was in progress. Waiting lets the second runner do
     * its (idempotent, now no-op) pass and then assert on a settled state.
     */
    private const LOCK = 'lf:fines-move-to-private';
    private const LOCK_WAIT_SECONDS = 600;

    public function handle(): int
    {
        $locked = $this->acquireLock();
        if (! $locked) {
            $this->warn('Could not take the fines-move lock within '
                . self::LOCK_WAIT_SECONDS . 's — proceeding anyway (no worse than before the lock existed).');
        }

        try {
            return $this->relocateAll();
        } finally {
            if ($locked) {
                $this->releaseLock();
            }
        }
    }

    /**
     * Wait for the exclusive lock. A driver without GET_LOCK (sqlite in tests)
     * has no concurrency to guard against, so treat it as acquired.
     */
    private function acquireLock(): bool
    {
        try {
            $row = DB::selectOne('SELECT GET_LOCK(?, ?) AS ok', [self::LOCK, self::LOCK_WAIT_SECONDS]);
        } catch (\Throwable $e) {
            return true;
        }

        return (bool) ($row && (int) $row->ok === 1);
    }

    private function releaseLock(): void
    {
        try {
            DB::select('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        } catch (\Throwable $e) {
            // Session-scoped: it dies with the connection either way.
        }
    }

    private function relocateAll(): int
    {
        $disk = ProcessManagementController::FINE_DISK;
        $dryRun = (bool) $this->option('dry-run');

        $moved = $skipped = $missing = $failed = 0;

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
                    // The public file stays readable — that's the leak this command
                    // exists to close, so it MUST surface in the exit code (#187
                    // review HIGH-3), not just as a warning line.
                    $this->error("FINE #{$fine->id}: copy failed, leaving the public file in place");
                    $failed++;
                    continue;
                }
                $this->harden($fine->path);
                Storage::disk('public')->delete($fine->path);
            }

            $moved++;
        }

        // MED-1 (#187 review): the loop above is row-driven, so a stray file with no
        // BankFine row (a FINE whose row was deleted without its file) stays publicly
        // readable. Sweep the directory itself and quarantine any such orphan.
        $quarantined = 0;
        if (! $dryRun) {
            $quarantined = $this->quarantinePublicOrphans();
        }

        // BankFine::path is relative to whichever disk holds it, so nothing to
        // repoint — but the emptied public directories (and the symlinked copies
        // they expose) must go, or the old URLs keep resolving to leftovers.
        if (! $dryRun) {
            $this->pruneEmptyPublicFineDirs();
        }

        $this->info("FINEs moved: {$moved} | already private: {$skipped} | missing: {$missing} | copy failed: {$failed} | orphans quarantined: {$quarantined}");
        if ($quarantined > 0) {
            $this->warn("{$quarantined} orphaned public FINE file(s) were moved to private quarantine (fines-quarantine/). "
                . "NOTE: this count is from THIS environment only — run the command on production to sweep prod.");
        }

        // A missing-on-both-disks row is a data anomaly; a copy failure is an open
        // leak. Either is an incomplete move, so fail loudly.
        return ($missing > 0 || $failed > 0) ? self::FAILURE : self::SUCCESS;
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

        $root = rtrim($disk->path(''), '/');
        $owner = @fileowner($root);
        $group = @filegroup($root);

        // MED-2 (#187 review): chown the FILE *and every directory this command
        // created above it*, walking up to the disk root — exactly what the
        // entrypoint's `chown -R storage` does. A private disk is visibility=private,
        // so fines/ and fines/{proposal_id} land 0700 root-owned when the command
        // runs as root; without chowning them www-data cannot traverse and every
        // migrated FINE 404s. (The same copy-paste bug is in #191's
        // MoveDocumentsToPrivateDisk::harden() — flag it for that PR.)
        $target = $full;
        while (true) {
            if ($owner !== false && $owner !== 0) {
                @chown($target, $owner);
            }
            if ($group !== false && $group !== 0) {
                @chgrp($target, $group);
            }
            $parent = dirname($target);
            if ($parent === $target || strlen($parent) <= strlen($root)) {
                break; // reached (or passed) the disk root — stop before touching it
            }
            $target = $parent;
        }
    }

    /**
     * Move stray files under public/fines/** that have NO BankFine row into a
     * PRIVATE quarantine dir (fines-quarantine/), so an orphan is never left
     * publicly readable. Returns the number quarantined. Files that DO belong to a
     * row are left to the row-driven loop above (moving them here would orphan the
     * row's path).
     */
    private function quarantinePublicOrphans(): int
    {
        $public = Storage::disk('public');
        if (! $public->exists('fines')) {
            return 0;
        }

        $rowPaths = BankFine::whereNotNull('path')->pluck('path')->all();
        $private = Storage::disk(ProcessManagementController::FINE_DISK);
        $quarantined = 0;

        foreach ($public->allFiles('fines') as $file) {
            if (in_array($file, $rowPaths, true)) {
                continue; // belongs to a row (or a failed copy) — not an orphan
            }

            $dest = ProcessManagementController::FINES_QUARANTINE_DIRECTORY . '/' . ltrim(substr($file, strlen('fines/')), '/');
            $private->put($dest, $public->get($file));
            if (! $private->exists($dest)) {
                $this->error("Orphan {$file}: quarantine copy failed, leaving it in place");
                continue;
            }
            $this->harden($dest);
            $public->delete($file);
            $this->warn("Orphan (no BankFine row) quarantined: public/{$file} -> {$private->path($dest)}");
            $quarantined++;
        }

        return $quarantined;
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
