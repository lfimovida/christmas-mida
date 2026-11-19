<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaProvenance;
use PHPUnit\Framework\TestCase;

/** LF-101078: the deterministic list_processes line is shown to the user as written. */
class MidaProvenanceCountLineTest extends TestCase
{
    public function test_zero_one_many_and_truncated(): void
    {
        $this->assertSame('Não foram encontrados processos.', MidaProvenance::processCountLine(0, 0));
        $this->assertSame('Foi encontrado 1 processo.', MidaProvenance::processCountLine(1, 1));
        $this->assertSame('Foram encontrados 12 processos.', MidaProvenance::processCountLine(12, 12));
        $this->assertSame('Foram encontrados 60 processos; mostram-se 50.', MidaProvenance::processCountLine(60, 50));
        $this->assertSame('Foram encontrados 2 processos; mostra-se 1.', MidaProvenance::processCountLine(2, 1));
    }

    public function test_never_writes_one_with_plural(): void
    {
        foreach ([[1, 1], [1, 0], [3, 1]] as [$total, $shown]) {
            $this->assertDoesNotMatchRegularExpression('/\b1 processos\b/u', MidaProvenance::processCountLine($total, $shown));
        }
    }
}
