<?php

namespace App\Support;

use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * LF-100891 — the receipts ZIP of the commission and salary exports.
 *
 * Before: entry names were the person's name with only spaces replaced (a
 * «/» or «..» survived, and two receipts of the same person and month
 * overwrote each other, so receipts went silently missing); the temporary
 * file was receipts_<YmdHis>.zip opened without OVERWRITE in a 0755 folder
 * (two exports in the same second shared one archive, and a leftover from
 * a failed export was appended to).
 *
 * Now: a slug of the name plus the user id and the row id (always unique),
 * a random temporary name, 0600, CREATE|OVERWRITE, removed on any failure
 * and after sending. AccountingExport already works this way.
 */
final class ReceiptZip
{
    private ZipArchive $zip;

    private string $path;

    private int $entries = 0;

    public function __construct(string $prefix)
    {
        $dir = storage_path('app/temp');
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create the temporary folder');
        }
        $this->path = $dir.'/'.$prefix.'_'.bin2hex(random_bytes(16)).'.zip';
        $this->zip = new ZipArchive;
        if ($this->zip->open($this->path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create ZIP file');
        }
    }

    /** «ana-silva_u12_03_2026_r345_receipt.pdf»: never a path, never a duplicate. */
    public static function entryName(?string $personName, int $userId, int $month, int $year, int $rowId, ?string $extension): string
    {
        $extension = strtolower((string) $extension);

        return sprintf(
            '%s_u%d_%02d_%d_r%d_receipt.%s',
            Str::slug((string) $personName) ?: 'sem-nome',
            $userId,
            $month,
            $year,
            $rowId,
            preg_match('/^[a-z0-9]{1,8}$/', $extension) ? $extension : 'pdf'
        );
    }

    public function add(string $entryName, string $contents): void
    {
        if (! $this->zip->addFromString($entryName, $contents)) {
            throw new RuntimeException('Cannot add a ZIP entry');
        }
        $this->entries++;
    }

    public function count(): int
    {
        return $this->entries;
    }

    /** The finished archive as a download (deleted after sending). */
    public function download(string $downloadName): BinaryFileResponse
    {
        if (! $this->zip->close()) {
            $this->discard();
            throw new RuntimeException('Cannot write ZIP file');
        }
        @chmod($this->path, 0600);

        return NoStore::apply(response()->download($this->path, $downloadName, ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true));
    }

    /** Drop the archive (an empty export, or a failure half-way). */
    public function discard(): void
    {
        try {
            $this->zip->close();
        } catch (\Throwable) {
            // Already closed, or never opened.
        }
        if (is_file($this->path) && ! @unlink($this->path)) {
            report(new RuntimeException('Could not delete a temporary receipts ZIP'));
        }
    }
}
