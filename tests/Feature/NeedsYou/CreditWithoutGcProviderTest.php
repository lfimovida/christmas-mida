<?php

namespace Tests\Feature\NeedsYou;

/** §6 — #11 credit_without_gc. */
class CreditWithoutGcProviderTest extends NeedsYouTestCase
{
    public function test_ceo_and_super_gc_count_the_live_unassigned_processes(): void
    {
        $ceo = $this->user('CEO');
        $super = $this->user('CreditManager');
        $gc = $this->user('CreditTeamManager');
        $consultant = $this->user('Consultant');

        $this->creditProcess(['credit_manager_id' => null, 'stage' => 'Novo']);
        $this->creditProcess(['credit_manager_id' => null, 'stage' => 'RGPD enviado']);
        $this->creditProcess(['credit_manager_id' => null, 'stage' => 'Cancelado']);
        $this->creditProcess(['credit_manager_id' => $gc->id, 'stage' => 'Novo']);

        foreach ([$ceo, $super] as $user) {
            $group = $this->group($user, 'credit_without_gc');
            $this->assertNotNull($group);
            $this->assertSame(2, $group->count);
            $this->assertSame('2 processos de crédito sem gestora', $group->items[0]->title);
            $this->assertSame(route('process.credit-manager.unassigned'), $group->items[0]->url);
        }

        $this->assertNoItem($consultant, 'credit_without_gc');
        $this->assertNoItem($gc, 'credit_without_gc', 'A GC já vê exatamente a lista dela.');
    }

    public function test_a_junior_district_director_only_counts_his_structure(): void
    {
        $ddj = $this->user('JuniorDistrictDirector');
        $mine = $this->user('Consultant', ['supervisor_id' => $ddj->id]);
        $other = $this->user('Consultant');

        $this->creditProcess(['credit_manager_id' => null, 'creator_id' => $mine->id, 'stage' => 'Novo']);
        $this->creditProcess(['credit_manager_id' => null, 'creator_id' => $other->id, 'stage' => 'Novo']);

        $this->assertSame(1, $this->group($ddj, 'credit_without_gc')?->count);
    }
}
