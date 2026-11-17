<?php

namespace Tests\Feature\NeedsYou;

/** #9 credit_pending_on_gc: o apanha-tudo, fora das etapas de #5/#8. */
class CreditPendingOnGcProviderTest extends NeedsYouTestCase
{
    public function test_gc_side_stages_outside_the_document_steps_show_for_the_gc_only(): void
    {
        $gcA = $this->user('CreditTeamManager');
        $gcB = $this->user('CreditTeamManager');
        $consultant = $this->user('Consultant');

        $rgpd = $this->creditProcess(['credit_manager_id' => $gcA->id, 'creator_id' => $consultant->id, 'stage' => 'RGPD Submetido'], 'Ana Martins');
        $approved = $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Crédito Aprovado'], 'Rui Tavares');
        $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Documentos em validação']); // #5
        $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Documentos Aprovados']);    // #8
        $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Simulação banco']);         // Banco
        $this->creditProcess(['credit_manager_id' => $gcA->id, 'stage' => 'Escriturado']);             // fechado

        $group = $this->group($gcA, 'credit_pending_on_gc');
        $this->assertNotNull($group);
        $this->assertSame(2, $group->count);
        $this->assertEqualsCanonicalizing([$rgpd->id, $approved->id], array_map(fn ($i) => $i->subjectId, $group->items));
        $this->assertSame('Ana Martins · RGPD Submetido', collect($group->items)->firstWhere('subjectId', $rgpd->id)->title);

        $this->assertNoItem($gcB, 'credit_pending_on_gc');
        $this->assertNoItem($consultant, 'credit_pending_on_gc', 'O consultor não é gestora.');
    }

    public function test_a_manual_pin_to_the_gc_brings_a_consultant_stage_in_and_pending_documents_take_it_out(): void
    {
        $gc = $this->user('CreditTeamManager');

        $pinned = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'Novo'], 'Pino Manual');
        $this->rawUpdate('proposals', $pinned->id, ['pending_side_manual' => 1, 'pending_side' => 'GC']);

        $withDocs = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'RGPD Submetido']);
        $this->pendingDocument($withDocs);

        $group = $this->group($gc, 'credit_pending_on_gc');
        $this->assertSame([$pinned->id], array_map(fn ($i) => $i->subjectId, $group->items));
        $this->assertSame(1, $group->count);
    }
}
