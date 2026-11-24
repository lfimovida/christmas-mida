<?php

namespace Tests\Feature\NeedsYou;

/**
 * §6 — #4 credit_pending_on_consultant: só as próprias linhas, lado efetivo C.
 */
class CreditPendingOnConsultantProviderTest extends NeedsYouTestCase
{
    public function test_consultant_sees_his_novo_process_and_the_colleague_and_his_director_do_not(): void
    {
        $director = $this->user('TeamDirector');
        $a = $this->user('Consultant', ['supervisor_id' => $director->id]);
        $b = $this->user('Consultant', ['supervisor_id' => $director->id]);

        $process = $this->creditProcess(['creator_id' => $a->id, 'stage' => 'Novo'], 'Ana Martins');
        $this->creditProcess(['creator_id' => $a->id, 'stage' => 'RGPD enviado']); // lado Cliente

        $group = $this->group($a, 'credit_pending_on_consultant');
        $this->assertNotNull($group);
        $this->assertSame(1, $group->count);
        $this->assertSame('Ana Martins · Novo', $group->items[0]->title);
        $this->assertSame('Falta o teu passo.', $group->items[0]->subtitle);
        $this->assertSame(route('process.detail', ['processId' => $process->detailKey()]), $group->items[0]->url);

        $this->assertNoItem($b, 'credit_pending_on_consultant', 'O colega não tem processos.');
        $this->assertNoItem($director, 'credit_pending_on_consultant', 'A estrutura não conta: só as próprias linhas.');
    }

    public function test_a_manual_pin_to_the_client_removes_it_and_a_stale_column_does_not_hide_it(): void
    {
        $a = $this->user('Consultant');
        $process = $this->creditProcess(['creator_id' => $a->id, 'stage' => 'Novo'], 'Ana Martins');

        $this->rawUpdate('proposals', $process->id, ['pending_side_manual' => 1, 'pending_side' => 'Cliente']);
        $this->assertNoItem($a, 'credit_pending_on_consultant', 'Pino manual para o cliente.');

        // Sem pino, a coluna desatualizada (um avanço em SQL cru) não manda: a etapa manda.
        $this->rawUpdate('proposals', $process->id, ['pending_side_manual' => 0, 'pending_side' => 'Cliente']);
        $this->assertSame(1, $this->group($a, 'credit_pending_on_consultant')?->count);
    }

    public function test_assigned_counts_too_and_the_trainee_gets_nothing(): void
    {
        $a = $this->user('Consultant');
        $this->creditProcess(['assigned_id' => $a->id, 'stage' => 'Novo'], 'Rui Tavares');
        $this->assertSame(1, $this->group($a, 'credit_pending_on_consultant')?->count);

        $trainee = $this->user('Trainee');
        $this->creditProcess(['creator_id' => $trainee->id, 'stage' => 'Novo']);
        $this->assertNoItem($trainee, 'credit_pending_on_consultant', 'Formando: só demonstração.');
    }
}
