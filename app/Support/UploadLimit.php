<?php

namespace App\Support;

/**
 * Resolves the effective Academia video upload limit (LF-100061).
 *
 * The app-side cap (config academy.video_max_upload_mb) is bounded by what PHP
 * itself will accept: upload_max_filesize (per file) and post_max_size (whole
 * request). A POST larger than post_max_size dies in PHP before Laravel
 * validation ever runs, so the UI and validation messages must never promise
 * more than the smallest of the three.
 */
class UploadLimit
{
    /**
     * Convert a php.ini size shorthand ("512M", "2G", "1024K", "536870912")
     * to whole megabytes (floored). Returns null for "no limit" values
     * (empty string, 0, negative) — PHP treats those as unlimited.
     */
    public static function iniToMb(?string $value): ?int
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        // PHP's own shorthand semantics: leading integer, optional K/M/G
        // suffix (case-insensitive); anything after the number is ignored.
        $number = (int) trim($value);
        if ($number <= 0) {
            return null; // 0 / -1 mean "unlimited"
        }

        $bytes = match (strtoupper(substr(trim($value), -1))) {
            'G' => $number * 1024 * 1024 * 1024,
            'M' => $number * 1024 * 1024,
            'K' => $number * 1024,
            default => $number,
        };

        return intdiv($bytes, 1024 * 1024);
    }

    /**
     * Effective per-video upload limit in MB:
     * min(app config, PHP upload_max_filesize, PHP post_max_size).
     *
     * Parameters exist for testability; by default the live config and the
     * current PHP ini values are used. Non-positive/unlimited values are
     * ignored when taking the minimum.
     */
    public static function effectiveVideoUploadMb(
        ?int $configMb = null,
        ?string $uploadMaxFilesize = null,
        ?string $postMaxSize = null,
    ): int {
        $configMb ??= (int) config('academy.video_max_upload_mb');

        $candidates = array_filter([
            $configMb > 0 ? $configMb : null,
            self::iniToMb($uploadMaxFilesize ?? (string) ini_get('upload_max_filesize')),
            self::iniToMb($postMaxSize ?? (string) ini_get('post_max_size')),
        ], fn (?int $mb) => $mb !== null && $mb > 0);

        // Everything claims "unlimited" — fall back to the product cap (2 GB)
        // rather than advertising an infinite limit.
        return $candidates === [] ? 2048 : min($candidates);
    }
}
