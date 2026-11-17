<?php

namespace Tests\Unit\DynamicSettings;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Support\ProcessReadiness;

class ProcessReadinessTest extends TestCase
{
    public function test_consumed_ready_is_lost_by_wait_until_but_retained_by_readiness_helper(): void
    {
        $input = new InputStream;
        $process = new Process([PHP_BINARY, '-r', 'echo "READY\n"; flush(); fgets(STDIN);'], null, null, $input, 10);
        try {
            $process->start();
            ProcessReadiness::waitFor($process, 'READY');
            $this->assertStringContainsString('READY', $process->getOutput());
            $this->assertTrue($process->isRunning());
            $input->write("GO\n");
            $input->close();
            // No new READY bytes remain for waitUntil's local callback.
            $this->assertFalse($process->waitUntil(fn ($type, $chunk) => str_contains($chunk, 'READY')));
            ProcessReadiness::waitFor($process, 'READY');
            $this->assertSame(0, $process->getExitCode());
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    public function test_split_marker_is_accumulated_without_sleep_or_retry(): void
    {
        $input = new InputStream;
        $process = new Process([PHP_BINARY, '-r', 'echo "REA"; flush(); fgets(STDIN); echo "DY\n";'], null, null, $input, 10);
        try {
            $process->start();
            ProcessReadiness::waitFor($process, 'REA');
            $input->write("GO\n");
            $input->close();
            ProcessReadiness::waitFor($process, 'READY');
            $process->wait();
            $this->assertSame(0, $process->getExitCode());
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    public function test_premature_exit_is_reported_instead_of_retried(): void
    {
        $process = new Process([PHP_BINARY, '-r', 'exit(3);'], null, null, null, 10);
        $process->start();
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('exit=3');
        ProcessReadiness::waitFor($process, 'READY');
    }
}
