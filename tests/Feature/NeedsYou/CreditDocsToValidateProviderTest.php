<?php

namespace Tests\Feature\NeedsYou;

/**
 * §6 — #5 credit_docs_to_validate: a GC com o processo atribuído vê; a outra
 * GC e o CEO (que entra no ecrã mas não é a bola dele) não; o imóvel não conta.
 */
class CreditDocsToValidateProviderTest extends NeedsYouTestCase
{
    public function test_only_the_assigned_gc_sees_her_pending_documents(): void
    {
        $gcA = $this->user('CreditTeamManager');
        $gcB = $this->user('CreditTeamManager');
        $ceo = $this->user('CEO');

        $process = $this->creditProcess([
            'credit_manager_id' => $gcA->id,
            'stage' => 'Documentos em validação',
            'docs_submitted_at' => now()->subDays(3),
        ], 'Ana Martins');
        $this->pendingDocument($process);
        $this->pendingDocument($process); // dois documentos, um processo

        $group = $this->group($gcA, 'credit_docs_to_validate');
        $this->assertNotNull($group);
        $this->assertSame(1, $group->count, 'Conta processos, não documentos.');
        $this->assertSame('Validar documentos · Ana Martins', $group->items[0]->title);
        $this->assertSame('Submetidos há 3 dias. Se devolveres, o prazo do cliente recomeça.', $group->items[0]->subtitle);
        $this->assertSame('Validar', $group->items[0]->actionLabel);
        $this->assertSame(route('process.detail', ['processId' => $process->detailKey()]), $group->items[0]->url);

        $this->assertNoItem($gcB, 'credit_docs_to_validate', 'Não é dela.');
        $this->assertNoItem($ceo, 'credit_docs_to_validate', 'Não é a bola do CEO.');
    }

    public function test_property_slot_documents_and_closed_processes_do_not_count(): void
    {
        $gc = $this->user('CreditTeamManager');

        $property = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'Documentos em validação']);
        $this->pendingDocument($property, propertySlot: true);

        $closed = $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'Cancelado']);
        $this->pendingDocument($closed);

        $this->assertNoItem($gc, 'credit_docs_to_validate');
    }
}
