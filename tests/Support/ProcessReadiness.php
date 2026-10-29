<?php

namespace Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

final class ProcessReadiness
{
    public static function waitFor(Process $process, string $marker): void
    {
        do {
            // isRunning() itself drains pipes on Windows. Inspect cumulative
            // output, including bytes drained before this helper was entered.
            $running = $process->isRunning();
            if (str_contains($process->getOutput(), $marker)) {
                return;
            }
            if (! $running) {
                break;
            }
            $process->checkTimeout();
            usleep(1000);
        } while (true);

        Assert::fail('Process exited before '.$marker.'; exit='.$process->getExitCode()
            .'; stdout='.substr($process->getOutput(), -4096).'; stderr='.substr($process->getErrorOutput(), -4096));
    }
}
