<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Models\Voucher;
use App\Services\DocumentStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * LF-100075 — move client and staff documents off the public disk.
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
 * Idempotent: rows already private are skipped, so it is safe to re-run — and
 * safe to run before deploying the code, since every read path falls back to the
 * public disk for as long as a file is still there.
 */
class MoveDocumentsToPrivateDisk extends Command
{
    protected $signature = 'documents:move-to-private
                            {--dry-run : List what would move without touching any file}';

    protected $description = 'Move client/personal documents from the public disk to the private disk (LF-100075)';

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

    private int $moved = 0;
    private int $skipped = 0;
    private int $missing = 0;
    private int $urlsCleared = 0;

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // Artisan reuses the command instance, so a second call in the same
        // process would otherwise report the first run's numbers on top.
        $this->moved = $this->skipped = $this->missing = $this->urlsCleared = 0;

        foreach (Document::whereNotNull('path')->cursor() as $document) {
            $this->relocate('Document #' . $document->id, $document, $dryRun);
        }

        foreach (Voucher::whereNotNull('path')->cursor() as $voucher) {
            $this->relocate('Voucher #' . $voucher->id, $voucher, $dryRun);
        }

        if (!$dryRun) {
            $this->pruneEmptyPublicDirs();
        }

        $this->info(sprintf(
            'Files moved: %d | already private: %d | missing: %d | stale URLs cleared: %d',
            $this->moved,
            $this->skipped,
            $this->missing,
            $this->urlsCleared
        ));

        // A missing file is a pre-existing inconsistency (a row whose file was
        // deleted by hand), not a failure of this command — report it loudly but
        // don't fail the deploy over it.
        return self::SUCCESS;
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
            $source = Storage::disk('public')->readStream($path);
            if ($source === false || $source === null) {
                $this->error("{$label}: could not read the public file, leaving it in place");
                return;
            }

            Storage::disk($private)->writeStream($path, $source);
            if (is_resource($source)) {
                fclose($source);
            }

            if (!Storage::disk($private)->exists($path)) {
                $this->error("{$label}: copy failed, leaving the public file in place");
                return;
            }

            @chmod(Storage::disk($private)->path($path), 0600);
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

        $row->forceFill(['url' => null])->save();
        $this->urlsCleared++;
    }

    /**
     * Remove the emptied public directories, so nothing keeps resolving under
     * /storage/. Only the directories this command owns are touched, and only
     * when they hold no files: an orphan (a file whose row is gone) is reported
     * instead of being silently discarded.
     */
    private function pruneEmptyPublicDirs(): void
    {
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
                    $this->pruneDirectory($houseDir . '/documents');
                }
                continue;
            }

            foreach ($public->directories($root) as $child) {
                $this->pruneDirectory($child);
            }
            $this->pruneDirectory($root);
        }
    }

    private function pruneDirectory(string $directory): void
    {
        $public = Storage::disk('public');

        if (!$public->exists($directory)) {
            return;
        }

        $files = $public->files($directory);
        $subdirectories = $public->directories($directory);

        if (empty($files) && empty($subdirectories)) {
            $public->deleteDirectory($directory);
            return;
        }

        if (!empty($files)) {
            $this->warn(sprintf(
                'public/%s still holds %d unreferenced file(s) — left in place for manual review',
                $directory,
                count($files)
            ));
        }
    }
}
