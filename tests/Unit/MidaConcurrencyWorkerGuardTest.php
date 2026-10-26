<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class MidaConcurrencyWorkerGuardTest extends TestCase
{
    #[TestWith(['lf_seguros', 'lf_seguros'])]
    #[TestWith(['production', 'production'])]
    #[TestWith(['test_synthetic', 'test_other'])]
    #[TestWith(['test_synthetic.invalid', 'test_synthetic.invalid'])]
    #[TestWith(['', 'test_synthetic'])]
    public function test_worker_rejects_unsafe_or_mismatched_database_before_bootstrap(string $expected, string $actual): void
    {
        $worker = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/MidaRoundThreeConcurrencyWorker.php'], env: [
            'APP_ENV' => 'testing', 'APP_BASE_PATH' => 'nonexistent-bootstrap-path', 'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => $actual, 'MIDA_EXPECTED_TEST_DATABASE' => $expected,
        ]);
        $this->assertSame(20, $worker->run());
        $this->assertSame('', $worker->getErrorOutput());
        $this->assertSame('', $worker->getOutput());
    }
}
