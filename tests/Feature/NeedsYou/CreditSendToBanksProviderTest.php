<?php

namespace Tests\Feature\NeedsYou;

/** #8 credit_send_to_banks. */
class CreditSendToBanksProviderTest extends NeedsYouTestCase
{
    public function test_approved_documents_not_yet_sent_show_for_the_gc_only(): void
    {
        $gcA = $this->user('CreditTeamManager');
        $gcB = $this->user('CreditTeamManager');
        $ceo = $this->user('CEO');

        $process = $this->creditProcess([
            'credit_manager_id' => $gcA->id,
            'stage' => 'Documentos Aprovados',
            'docs_approved_at' => now()->subDays(2),
            'banks_first_sent_at' => null,
        ], 'Marta Lopes');
        $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Documentos Aprovados', 'docs_approved_at' => now()->subDays(5), 'banks_first_sent_at' => now()]);
        $this->creditProcess(['credit_manager_id' => $gcB->id, 'stage' => 'Documentos Aprovados', 'docs_approved_at' => now()]);

        $group = $this->group($gcA, 'credit_send_to_banks');
        $this->assertNotNull($group);
        $this->assertSame(1, $group->count);
        $this->assertSame('Enviar aos bancos · Marta Lopes', $group->items[0]->title);
        $this->assertSame('Documentos aprovados há 2 dias.', $group->items[0]->subtitle);
        $this->assertSame('Enviar', $group->items[0]->actionLabel);
        $this->assertSame($process->id, $group->items[0]->subjectId);

        $this->assertSame(1, $this->group($gcB, 'credit_send_to_banks')?->count, 'A GC B só vê o dela.');
        $this->assertNoItem($ceo, 'credit_send_to_banks');
    }
}
