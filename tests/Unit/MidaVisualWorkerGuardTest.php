<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class MidaVisualWorkerGuardTest extends TestCase
{
    #[TestWith([''])]
    #[TestWith(['test_other'])]
    #[TestWith(['test_visual_guard'])]
    public function test_worker_refuses_missing_or_inconsistent_connection_before_autoload(string $database): void
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/Support/midaVisualActivationWorker.php', 'activate'], env: [
            'APP_ENV' => 'testing', 'APP_BASE_PATH' => 'nonexistent-bootstrap-path',
            'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '1',
            'DB_DATABASE' => $database, 'LF_TEST_DATABASE' => 'test_visual_guard',
            'LF_LOCAL_SYNTHETIC_ONLY' => '1', 'DB_URL' => '', 'DATABASE_URL' => '',
            'LF_TEST_DB_CONFIG' => '{}', 'LF_TEST_DB_IDENTITY' => '{}',
        ]);
        $process->setTimeout(5);
        $this->assertSame(20, $process->run());
        $this->assertSame('', $process->getOutput());
        $this->assertSame('', $process->getErrorOutput());
    }
}
