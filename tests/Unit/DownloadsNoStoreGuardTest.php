<?php

namespace Tests\Unit;

use App\Support\NoStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * LF-101035 — every file download in a controller leaves with no-store.
 *
 * NoStoreForPages skips Binary/Streamed responses by design (LF-100558), and
 * response()->download()/file() build a BinaryFileResponse that marks itself
 * `public` AFTER the headers given to it. So each download either goes
 * through NoStore::apply() or passes `no-store` in its own headers (which
 * survives `public`: no-store wins). The few that are meant to be cached, or
 * set their own value on purpose, are listed below with the reason.
 */
class DownloadsNoStoreGuardTest extends TestCase
{
    private const CALLS = ['->download(', 'streamDownload(', 'response()->file('];

    /** file => why its downloads are exempt */
    private const EXEMPT = [
        'HouseImageController.php' => 'public listing photos, meant to be cached',
        'AcademyModulesController.php' => 'training videos with Range requests; no client data',
        'MarketingStudioController.php' => 'sets its own Cache-Control on purpose (generated marketing images)',
        'HouseVirtualTourMediaController.php' => 'sets its own Cache-Control on purpose (public tour media)',
    ];

    public function test_every_controller_download_is_no_store(): void
    {
        $offenders = [];
        $checked = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app/Http/Controllers')) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php' || isset(self::EXEMPT[$file->getFilename()])) {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            foreach (self::CALLS as $call) {
                $offset = 0;
                while (($at = strpos($src, $call, $offset)) !== false) {
                    $offset = $at + strlen($call);
                    $lineStart = strrpos(substr($src, 0, $at), "\n") + 1;
                    $line = substr($src, $lineStart, $at - $lineStart);
                    if ($this->isComment($line)) {
                        continue; // a comment that names the call
                    }
                    // ReceiptZip::download() applies NoStore itself (app/Support/ReceiptZip.php).
                    if ($call === '->download(' && str_ends_with($line, '$zip')) {
                        continue;
                    }
                    $checked++;
                    $statementStart = max(strrpos(substr($src, 0, $at), ';') ?: 0, strrpos(substr($src, 0, $at), '{') ?: 0);
                    $before = substr($src, $statementStart, $at - $statementStart);
                    $args = $this->callArguments($src, $at + strlen($call) - 1);
                    if (str_contains($before, 'NoStore::apply(') || str_contains($args, 'no-store')) {
                        continue;
                    }
                    $offenders[] = $file->getFilename().':'.(substr_count($src, "\n", 0, $at) + 1);
                }
            }
        }

        $this->assertGreaterThan(15, $checked, 'the scan must actually find the downloads');
        $this->assertSame([], $offenders, 'download without no-store: wrap it in NoStore::apply() (LF-101035)');
    }

    /**
     * The third shape (#1422 review, t42): a plain response() carrying a
     * Content-Disposition. NoStoreForPages skips it (attachment, or a non-HTML
     * type), so it left as `no-cache, private`. The statement that sets the
     * header must also go through NoStore::apply() or say no-store itself.
     */
    public function test_every_response_with_a_content_disposition_is_no_store(): void
    {
        $offenders = [];
        $checked = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app/Http/Controllers')) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php' || isset(self::EXEMPT[$file->getFilename()])) {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            $offset = 0;
            while (($at = strpos($src, "'Content-Disposition'", $offset)) !== false) {
                $offset = $at + 1;
                $lineStart = strrpos(substr($src, 0, $at), "\n") + 1;
                if ($this->isComment(substr($src, $lineStart, $at - $lineStart))) {
                    continue;
                }
                $checked++;
                // The statement around it: from the previous line-ending «;» to the next one
                // (a disposition value holds «attachment; filename», so mid-line «;» is not an end).
                $start = strrpos(substr($src, 0, $at), ";\n") ?: 0;
                $end = strpos($src, ";\n", $at) ?: strlen($src);
                $statement = substr($src, $start, $end - $start);
                if (str_contains($statement, 'NoStore::apply(') || str_contains($statement, 'no-store')) {
                    continue;
                }
                $offenders[] = $file->getFilename().':'.(substr_count($src, "\n", 0, $at) + 1);
            }
        }

        $this->assertGreaterThan(10, $checked, 'the scan must actually find the dispositions');
        $this->assertSame([], $offenders, 'Content-Disposition without no-store: wrap the response in NoStore::apply() (LF-101035)');
    }

    private function isComment(string $linePrefix): bool
    {
        $trimmed = ltrim($linePrefix);

        return str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '#');
    }

    public function test_no_store_survives_the_public_flag_of_a_file_response(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lf101035');
        file_put_contents($path, 'x');
        try {
            $response = NoStore::apply(new BinaryFileResponse($path, 200, [], true));
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringNotContainsString('public', $response->headers->get('Cache-Control'));

            $streamed = NoStore::apply(new StreamedResponse(fn () => print 'x'));
            $this->assertStringContainsString('no-store', $streamed->headers->get('Cache-Control'));
        } finally {
            @unlink($path);
        }
    }

    /** The text inside the call's parentheses (strings and nesting tolerated). */
    private function callArguments(string $src, int $open): string
    {
        $depth = 0;
        $len = strlen($src);
        for ($i = $open; $i < $len; $i++) {
            $ch = $src[$i];
            if ($ch === "'" || $ch === '"') {
                $end = $i + 1;
                while ($end < $len && $src[$end] !== $ch) {
                    $end += $src[$end] === '\\' ? 2 : 1;
                }
                $i = $end;

                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')' && --$depth === 0) {
                return substr($src, $open, $i - $open + 1);
            }
        }

        return '';
    }
}
