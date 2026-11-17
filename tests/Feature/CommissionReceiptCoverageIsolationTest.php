<?php

namespace Tests\Feature;

use App\Models\Policy;
use App\Services\Commissions\BaseCommissionCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Depends;
use ReflectionProperty;
use Tests\TestCase;

/**
 * LF-100424: o memo estático do início da cobertura de recibos
 * (BaseCommissionCalculator::monthsPaidFromReceipts) não pode passar de um
 * teste para o seguinte. Os dois testes correm por esta ordem (a da
 * declaração): o primeiro resolve o memo sem o repor; o segundo tem de
 * começar com ele por resolver.
 *
 * Mutação: tirar o forgetReceiptCoverage() de Tests\TestCase::setUpTraits() —
 * o segundo teste fica vermelho com o memo do primeiro.
 */
class CommissionReceiptCoverageIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_resolved_coverage_memo_stays_resolved(): void
    {
        // Sem recibos pagos, não há cobertura: o cálculo cai na aritmética de
        // datas (null), e o memo fica resolvido para o resto do processo.
        $this->assertNull(BaseCommissionCalculator::monthsPaidFromReceipts(new Policy()));

        // Âncora: o memo ficou mesmo resolvido (e ninguém o repôs).
        $this->assertTrue($this->memo('receiptCoverageResolved'));
    }

    // Sem o primeiro teste antes, este passava sem provar nada: o Depends
    // salta-o em vez disso (corrido sozinho, ou numa ordem aleatória).
    #[Depends('test_a_resolved_coverage_memo_stays_resolved')]
    public function test_the_next_test_starts_with_the_memo_unresolved(): void
    {
        $this->assertFalse($this->memo('receiptCoverageResolved'));
        $this->assertNull($this->memo('receiptCoverageStart'));
    }

    private function memo(string $property): mixed
    {
        return (new ReflectionProperty(BaseCommissionCalculator::class, $property))->getValue();
    }
}
