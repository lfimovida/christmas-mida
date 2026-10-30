<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Mida\MidaToolEvidence;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MidaMemoryEvidenceTest extends TestCase
{
    public static function memoryTools(): array
    {
        return [['remember'], ['forget']];
    }

    #[DataProvider('memoryTools')]
    public function test_memory_tools_are_never_captured_or_replayed_as_dry_run_writes(string $tool): void
    {
        // Resolving the registry here would permit another real memory write.
        $this->app->bind(\App\Services\Mida\MidaToolRegistry::class, fn () => throw new \LogicException('Unexpected registry resolution.'));
        $result = (new MidaToolEvidence)->capture($tool, ['key' => 'style', 'value' => 'Prefiro respostas curtas.'], ['ok' => true, 'content' => '{}'], new User);
        $this->assertNull($result);
    }
}
