<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Models\Voucher;
use App\Services\DocumentStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * LF-100089 — move client and staff documents off the public disk.
 *
 * Until now every ad-hoc upload (process documents, the document library, the
 * academy's documents and candidate files, imóvel documents, vales) landed under
 * storage/app/public/, which `storage:link` publishes at /storage/... with no
 * authentication whatsoever — and the absolute URL was persisted in the row and
 * shipped to the frontend. Identity documents, payslips, bank statements,
 * certidões de registo criminal and IBAN proofs were all readable by anyone
 * holding (or guessing) a URL.
 *
 * The application now stores and streams them from the private disk; this
 * command relocates what is already there and clears the stale absolute URLs.
 *
 * Idempotent: rows already private are skipped, so it is safe to re-run. It is
 * also safe to run ahead of the code deploy — every read path falls back to the
 * public disk for as long as a file is still there — but run it AFTER the schema
 * migrations of this batch: vouchers.url is NOT NULL until 115900, and clearing
 * a stale URL against the old schema throws.
 */
class MoveDocumentsToPrivateDisk extends Command
{
    protected $signature = 'documents:move-to-private
                            {--dry-run : List what would move without touching any file}';

    protected $description = 'Move client/personal documents from the public disk to the private disk (LF-100089)';

    /**
     * Public-disk directories this command owns. Anything else under
     * storage/app/public (news images, homepage and marketing assets, avatars,
     * imóvel photos, academy module videos) is a genuinely public asset and is
     * deliberately left alone.
     */
    private const OWNED_PREFIXES = [
        'documents/',
        'academy/documents/',
        'academy/candidates/',
        'vouchers/',
        'houses/', // only the .../documents/ files, which is where doc rows point
    ];

    /**
     * Where an unreferenced public file is parked instead of being left
     * web-served. Not deleted: an orphan may still be somebody's only copy.
     */
    private const QUARANTINE = '_orphans';

    /**
     * MariaDB advisory lock name. `app` and `scheduler` build from the same image
     * and both run `artisan migrate --force` from the entrypoint against the same
     * DB and the same storage volume, so this command runs TWICE, concurrently.
     * That was harmless while every migration was schema DDL or an idempotent
     * seeder; this one moves and deletes files, so the second runner would see
     * the first runner's not-yet-relocated files as orphans and quarantine them
     * out from under it. A DB-level lock is the only shared primitive both
     * containers are guaranteed to have (CACHE_STORE may well be per-container).
     */
    private const LOCK = 'lf:documents-move-to-private';

    private int $moved = 0;
    private int $skipped = 0;
    private int $missing = 0;
    private int $urlsCleared = 0;
    private int $failed = 0;
    private int $quarantined = 0;

    public function handle(): int
    {
        if (!$this->acquireLock()) {
            $this->warn('Another instance is already relocating documents — skipping this run.');
            return self::SUCCESS;
        }

        try {
            return $this->relocateAll();
        } finally {
            $this->releaseLock();
        }
    }

    private function relocateAll(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // Artisan reuses the command instance, so a second call in the same
        // process would otherwise report the first run's numbers on top.
        $this->moved = $this->skipped = $this->missing = 0;
        $this->urlsCleared = $this->failed = $this->quarantined = 0;

        foreach ($this->rowsWithFiles(Document::query()) as $document) {
            $this->relocate('Document #' . $document->id, $document, $dryRun);
        }

        foreach ($this->rowsWithFiles(Voucher::query()) as $voucher) {
            $this->relocate('Voucher #' . $voucher->id, $voucher, $dryRun);
        }

        $this->pruneEmptyPublicDirs($dryRun);

        $this->info(sprintf(
            ($dryRun ? '[dry-run] ' : '')
                . 'Files moved: %d | already private: %d | missing: %d | stale URLs cleared: %d'
                . ' | quarantined orphans: %d | failed: %d',
            $this->moved,
            $this->skipped,
            $this->missing,
            $this->urlsCleared,
            $this->quarantined,
            $this->failed
        ));

        if ($this->failed > 0) {
            $this->error("{$this->failed} file(s) could not be moved and are STILL on the public disk — re-run the command.");
        }

        // A missing file is a pre-existing inconsistency (a row whose file was
        // deleted by hand), not a failure of this command — report it loudly but
        // don't fail the deploy over it. A failed MOVE is different: the file is
        // still exposed, so the exit code has to say so.
        return $this->failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Rows that actually name a file. `whereNotNull('path')` alone admits the
     * empty string, and `Storage::exists('')` resolves to the disk ROOT — which
     * reports as existing, so the row is counted as already-private and a
     * `delete('')` is attempted against the public disk root.
     */
    private function rowsWithFiles($query)
    {
        return $query->whereNotNull('path')->where('path', '!=', '')->cursor();
    }

    /**
     * Try to become the only instance relocating documents. Returns false when
     * somebody else already holds the lock (see self::LOCK for why that happens
     * on every single deploy).
     *
     * A non-MariaDB connection (sqlite in tests) has no GET_LOCK; there is no
     * concurrency to guard against there, so treat it as acquired.
     */
    private function acquireLock(): bool
    {
        try {
            $row = DB::selectOne('SELECT GET_LOCK(?, 0) AS ok', [self::LOCK]);
        } catch (\Throwable $e) {
            return true;
        }

        return $row && (int) $row->ok === 1;
    }

    private function releaseLock(): void
    {
        try {
            DB::select('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        } catch (\Throwable $e) {
            // Nothing to release (or no GET_LOCK on this driver). The lock is
            // session-scoped, so it dies with the connection either way.
        }
    }

    /**
     * Move one row's file to the private disk and drop any absolute /storage URL
     * left in its `url` column. Works for both Document and Voucher: they share
     * the `path`/`url` shape.
     */
    private function relocate(string $label, $row, bool $dryRun): void
    {
        $private = DocumentStorageService::DISK;
        $path = $row->path;

        if (Storage::disk($private)->exists($path)) {
            $this->skipped++;
            // A leftover public copy of an already-migrated file is still a
            // leak — drop it.
            if (Storage::disk('public')->exists($path) && !$dryRun) {
                Storage::disk('public')->delete($path);
            }
            $this->clearStaleUrl($row, $dryRun);
            return;
        }

        if (!Storage::disk('public')->exists($path)) {
            $this->warn("{$label}: file missing on both disks ({$path})");
            $this->missing++;
            return;
        }

        $this->line(($dryRun ? '[dry-run] ' : '') . "{$label}: public -> {$private} ({$path})");

        if (!$dryRun) {
            // Stream the copy rather than reading the file into memory, and copy
            // before deleting: the two disks can sit on different filesystems,
            // and a half-done move must not lose the document.
            $expectedSize = Storage::disk('public')->size($path);

            $source = Storage::disk('public')->readStream($path);
            if ($source === false || $source === null) {
                $this->error("{$label}: could not read the public file, leaving it in place");
                $this->failed++;
                return;
            }

            // The private disk has 'throw' => true, so writeStream RAISES on an
            // unwritable destination rather than returning false. Uncaught, one
            // bad row would abort the whole command and leave every row after it
            // on the public disk — the exact outcome this command exists to
            // prevent. Treat it as this row's failure and carry on.
            try {
                Storage::disk($private)->writeStream($path, $source);
            } catch (\Throwable $e) {
                $this->error("{$label}: could not write to the private disk ({$e->getMessage()}) — public file left in place");
                $this->failed++;
                if (is_resource($source)) {
                    fclose($source);
                }
                return;
            }

            if (is_resource($source)) {
                fclose($source);
            }

            if (!Storage::disk($private)->exists($path)) {
                $this->error("{$label}: copy failed, leaving the public file in place");
                $this->failed++;
                return;
            }

            // Compare sizes before deleting the original. exists() alone would
            // accept a short write (a full disk truncates silently), and the
            // next step is irreversible.
            $writtenSize = Storage::disk($private)->size($path);
            if ($writtenSize !== $expectedSize) {
                $this->error(sprintf(
                    '%s: short write (%d of %d bytes) — public original kept, private copy discarded',
                    $label,
                    $writtenSize,
                    $expectedSize
                ));
                Storage::disk($private)->delete($path);
                $this->failed++;
                return;
            }

            $this->harden($path);
            Storage::disk('public')->delete($path);
            $this->clearStaleUrl($row, $dryRun);
        }

        $this->moved++;
    }

    /**
     * Null the persisted absolute URL of a file-backed row. It pointed at
     * /storage/... and stops resolving the moment the file moves; leaving it
     * would only feed a dead link to the frontend. Rows with no file (the
     * academy's external links) keep their url — that IS the document.
     */
    private function clearStaleUrl($row, bool $dryRun): void
    {
        if (!$row->url || $dryRun) {
            return;
        }

        try {
            // Don't touch updated_at: the library shows it as the document's
            // "modified" date, and a migration is not an edit.
            $row->timestamps = false;
            $row->forceFill(['url' => null])->save();
            $this->urlsCleared++;
        } catch (\Throwable $e) {
            // vouchers.url is NOT NULL until 2026_08_23_115900 runs. The deploy
            // orders those correctly, but this command is also meant to be
            // runnable by hand — and by this point the public original is
            // already gone, so an uncaught exception here would abandon every
            // remaining row on the public disk.
            $this->warn("could not clear the stale url ({$e->getMessage()})");
        } finally {
            $row->timestamps = true;
        }
    }

    /**
     * Clear out the public directories this command owns, so nothing under them
     * keeps resolving at /storage/. Files no row points at are NOT left behind:
     * they are the most dangerous ones. purgeDocuments() (RGPD withdrawal) sets
     * `path` to null but keeps the row, and replacing a candidate document used
     * to delete only the row — both leave a real client document on the public
     * disk that no query can reach, so the loops above skip it and it would go
     * on being downloadable at the URL it has always had. They are moved into a
     * private quarantine rather than deleted, because an orphan may still be
     * somebody's only copy of the file.
     */
    private function pruneEmptyPublicDirs(bool $dryRun): void
    {
        // A failed relocate deliberately leaves the public original in place and
        // tells the operator to re-run. The sweep below cannot tell that file
        // apart from a genuine orphan by looking at the disk, so don't let it
        // try: quarantining it would move the bytes out from under a row that
        // still points at the public path, and the document would 404 forever.
        // quarantine() re-checks the DB as well; this is the cheap outer guard.
        if ($this->failed > 0) {
            $this->warn('Skipping the orphan sweep: some files could not be moved and are still on the public disk.');
            return;
        }

        $public = Storage::disk('public');

        foreach (self::OWNED_PREFIXES as $prefix) {
            $root = rtrim($prefix, '/');

            if (!$public->exists($root)) {
                continue;
            }

            // houses/{id}/documents — the sibling image files under houses/{id}
            // are public on purpose and must survive.
            if ($root === 'houses') {
                foreach ($public->directories('houses') as $houseDir) {
                    $this->pruneDirectory($houseDir . '/documents', $dryRun);
                }
                continue;
            }

            foreach ($public->directories($root) as $child) {
                $this->pruneDirectory($child, $dryRun);
            }
            $this->pruneDirectory($root, $dryRun);
        }
    }

    private function pruneDirectory(string $directory, bool $dryRun): void
    {
        $public = Storage::disk('public');

        if (!$public->exists($directory)) {
            return;
        }

        foreach ($public->files($directory) as $orphan) {
            $this->quarantine($orphan, $dryRun);
        }

        // A nested layout (documents/a/b/c.pdf) would otherwise leave c.pdf
        // web-served and the tree undeletable.
        foreach ($public->directories($directory) as $child) {
            $this->pruneDirectory($child, $dryRun);
        }

        if ($dryRun) {
            return;
        }

        // Re-read: the directory is only removable once the orphans are out.
        if (empty($public->files($directory)) && empty($public->directories($directory))) {
            $public->deleteDirectory($directory);
        }
    }

    /**
     * Move one unreferenced public file into the private quarantine, keeping its
     * original relative path so it can be identified (and restored) later.
     */
    private function quarantine(string $path, bool $dryRun): void
    {
        // Ask the DB, not the counters. A file a row still points at is not an
        // orphan — whether the relocate pass skipped it, failed to move it, or
        // it was written after the pass started. Getting this wrong strands the
        // bytes in _orphans/ under a row that still names the public path, which
        // 404s the document permanently and cannot be repaired by re-running.
        if (Document::where('path', $path)->exists() || Voucher::where('path', $path)->exists()) {
            $this->error("public/{$path}: still referenced by a row and still on the public disk — NOT quarantined; re-run the command.");
            $this->failed++;
            return;
        }

        $private = Storage::disk(DocumentStorageService::DISK);
        $destination = self::QUARANTINE . '/' . $path;

        if ($private->exists($destination)) {
            // Already quarantined by an earlier run and re-created since, or a
            // name collision. Keep both.
            $destination = self::QUARANTINE . '/' . $path . '.' . now()->format('YmdHis');
        }

        if ($dryRun) {
            // The sweep is the only part of this command that touches files no
            // row names, so it is the part --dry-run most needs to show.
            $this->warn(sprintf(
                '[dry-run] orphan public/%s (no DB row) -> %s:%s',
                $path,
                DocumentStorageService::DISK,
                $destination
            ));
            $this->quarantined++;
            return;
        }

        $source = Storage::disk('public')->readStream($path);
        if ($source === false || $source === null) {
            $this->error("orphan public/{$path}: could not be read — STILL web-served");
            $this->failed++;
            return;
        }

        // Same as relocate(): a raise here would abandon the rest of the sweep
        // with the remaining orphans still web-served.
        try {
            $private->writeStream($destination, $source);
        } catch (\Throwable $e) {
            $this->error("orphan public/{$path}: quarantine copy failed ({$e->getMessage()}) — STILL web-served");
            $this->failed++;
            if (is_resource($source)) {
                fclose($source);
            }
            return;
        }

        if (is_resource($source)) {
            fclose($source);
        }

        if (!$private->exists($destination)) {
            $this->error("orphan public/{$path}: quarantine copy failed — STILL web-served");
            $this->failed++;
            return;
        }

        $this->harden($destination);
        Storage::disk('public')->delete($path);

        $this->warn(sprintf(
            'orphan public/%s (no DB row) -> %s:%s — review before deleting',
            $path,
            DocumentStorageService::DISK,
            $destination
        ));
        $this->quarantined++;
    }

    /**
     * Lock a freshly written private file down, and hand it to the user the web
     * server runs as.
     *
     * Deploys run artisan as ROOT (docker/entrypoint.sh) while apache serves as
     * www-data, and the private disk is visibility=private — so a root-owned
     * 0600 file is one the application cannot read back, and the document would
     * 404 straight after a migration that reported success. The owner is copied
     * from the disk root rather than hardcoded, so this holds wherever it runs.
     */
    private function harden(string $path): void
    {
        $disk = Storage::disk(DocumentStorageService::DISK);
        $full = $disk->path($path);

        @chmod($full, 0600);

        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }

        $root = rtrim($disk->path(''), '/');
        $owner = @fileowner($root);
        $group = @filegroup($root);

        // Chown the file AND every directory this command created above it,
        // walking up to (but not including) the disk root. A private disk is
        // visibility=private, so documents/ and its children land 0700 root-owned
        // when this runs as root under the entrypoint; without chowning them
        // www-data cannot traverse in and every migrated document 404s after a
        // migration that reported success. (Same fix as #187's
        // MoveFinesToPrivateDisk::harden(), whose review flagged it here.)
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
                break;
            }
            $target = $parent;
        }
    }
}
