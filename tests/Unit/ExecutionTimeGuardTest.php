<?php

namespace Tests\Unit;

use App\Support\ExecutionTime;
use Tests\TestCase;

/**
 * LF-100685: a bare set_time_limit() in app/ starts a CPU clock in the test
 * process and kills the full suite later. Everything goes through
 * ExecutionTime::extend().
 */
class ExecutionTimeGuardTest extends TestCase
{
    public function test_no_bare_time_limit_calls_in_app(): void
    {
        $allowed = (new \ReflectionClass(ExecutionTime::class))->getFileName();
        $offenders = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $file->getRealPath() === $allowed) {
                continue;
            }
            $code = '';
            foreach (token_get_all(file_get_contents($file->getRealPath())) as $t) {
                if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= is_array($t) ? $t[1] : $t;
            }
            if (preg_match('/\bset_time_limit\s*\(|max_execution_time/', $code)) {
                $offenders[] = str_replace(base_path() . '/', '', $file->getRealPath());
            }
        }

        $this->assertSame([], $offenders, 'use App\\Support\\ExecutionTime::extend() instead');
    }
}
