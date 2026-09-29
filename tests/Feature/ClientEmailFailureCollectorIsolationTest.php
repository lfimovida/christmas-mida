<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Depends;
use ReflectionProperty;
use Tests\TestCase;

/**
 * LF-100402: o colector estático de falhas de email ao cliente não pode passar
 * de um teste para o seguinte. Os dois testes correm por esta ordem (a da
 * declaração): o primeiro deixa uma falha por drenar, como faz um lembrete
 * agendado; o segundo tem de começar sem ela.
 *
 * Mutação: tirar o takeRecordedFailures() de Tests\TestCase::setUpTraits() —
 * o segundo teste fica vermelho com a falha do primeiro.
 */
class ClientEmailFailureCollectorIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failure_left_undrained_stays_in_the_collector(): void
    {
        $proposal = new Proposal();
        $proposal->id = 318;

        ProposalEmailLog::recordClientFailure($proposal, 'rgpd_consent_reminder', null, null, 'sem email');

        // Âncora: a falha ficou mesmo no colector (e ninguém a drenou).
        $this->assertSame([318], array_column($this->collector(), 'proposal_id'));
    }

    // Sem o primeiro teste antes, este passava sem provar nada: o Depends
    // salta-o em vez disso (corrido sozinho, ou numa ordem aleatória).
    #[Depends('test_a_failure_left_undrained_stays_in_the_collector')]
    public function test_the_next_test_starts_with_an_empty_collector(): void
    {
        $this->assertSame([], $this->collector());
    }

    private function collector(): array
    {
        return (new ReflectionProperty(ProposalEmailLog::class, 'recordedFailures'))->getValue();
    }
}
