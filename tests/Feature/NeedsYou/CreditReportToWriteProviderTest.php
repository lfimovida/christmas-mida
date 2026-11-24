<?php

namespace Tests\Feature\NeedsYou;

use App\Models\ProposalClientReport;

/** #7 credit_report_to_write. */
class CreditReportToWriteProviderTest extends NeedsYouTestCase
{
    public function test_banks_answered_and_no_report_sent_shows_for_the_gc_with_the_draft_hint(): void
    {
        $gcA = $this->user('CreditTeamManager');
        $gcB = $this->user('CreditTeamManager');

        $plain = $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Simulação banco', 'banks_responded_at' => now()->subDay()], 'Família Costa');
        $drafted = $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Simulação banco', 'banks_responded_at' => now()->subHours(2)], 'Marta Lopes');
        ProposalClientReport::create(['proposal_id' => $drafted->id, 'status' => 'draft', 'ai_draft_generated_at' => now()]);

        $sent = $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Simulação banco', 'banks_responded_at' => now()->subDays(2)]);
        ProposalClientReport::create(['proposal_id' => $sent->id, 'status' => 'sent', 'sent_at' => now()]);

        $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Simulação banco', 'banks_responded_at' => null]);

        $group = $this->group($gcA, 'credit_report_to_write');
        $this->assertNotNull($group);
        $this->assertSame(2, $group->count);

        $byId = collect($group->items)->keyBy('subjectId');
        $this->assertSame('Escrever relatório · Família Costa', $byId[$plain->id]->title);
        $this->assertSame('Os bancos responderam.', $byId[$plain->id]->subtitle);
        $this->assertSame('Escrever', $byId[$plain->id]->actionLabel);
        $this->assertSame('Os bancos responderam. Rascunho preparado pela Mida.', $byId[$drafted->id]->subtitle);
        $this->assertSame('Rever rascunho', $byId[$drafted->id]->actionLabel);

        $this->assertNoItem($gcB, 'credit_report_to_write');
    }
}
