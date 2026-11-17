<?php

namespace Tests\Feature\NeedsYou;

use App\Models\Lead;
use App\Models\User;

/**
 * §6 — #2 lead_in_centre e #3 leads_unowned_24h.
 */
class LeadInCentreProviderTest extends NeedsYouTestCase
{
    private function lead(array $attributes, int $ageHours = 2): Lead
    {
        $lead = Lead::create(array_merge(['name' => 'Lead', 'status' => 'novo', 'interest' => 'seguro'], $attributes));
        $this->rawUpdate('leads', $lead->id, ['created_at' => now()->subHours($ageHours), 'updated_at' => now()]);

        return $lead->fresh();
    }

    public function test_consultant_sees_pool_and_unowned_leads_but_not_a_colleagues_lead(): void
    {
        $consultant = $this->user('Consultant');
        $colleague = $this->user('Consultant');

        $pool = $this->lead(['name' => 'Nuno Batista', 'source' => 'centro_lf', 'pool_state' => 'pool'], 20);
        $unowned = $this->lead(['name' => 'Rita Sem Dono', 'source' => 'microsite'], 3);
        $this->lead(['name' => 'Da Colega', 'owner_id' => $colleague->id, 'assigned_consultant_id' => $colleague->id]);
        $this->lead(['name' => 'Ganha', 'source' => 'centro_lf', 'pool_state' => 'pool', 'status' => 'ganho']);

        $group = $this->group($consultant, 'lead_in_centre');

        $this->assertNotNull($group);
        $this->assertSame(2, $group->count);
        $this->assertEqualsCanonicalizing([$pool->id, $unowned->id], array_map(fn ($i) => $i->subjectId, $group->items));

        $first = collect($group->items)->firstWhere('subjectId', $pool->id);
        $this->assertSame('Nuno Batista · lead nova no centro', $first->title);
        $this->assertSame('Seguro · ninguém a apanhou há 20 h', $first->subtitle);
        $this->assertSame('Apanhar', $first->actionLabel);
        $this->assertSame(route('leads.show', $pool->id), $first->url);
        $this->assertSame(route('leads.index', ['origin' => 'centro_lf']), $group->moreUrl);

        $this->assertNotContains('leads_unowned_24h', $this->keys($consultant), 'Um consultor não distribui.');
    }

    public function test_a_distributor_gets_the_aggregate_instead_and_only_after_24h(): void
    {
        $coordinator = $this->user('Coordinator');

        $this->lead(['source' => 'centro_lf', 'pool_state' => 'pool'], 23);
        $old = $this->lead(['source' => 'centro_lf', 'pool_state' => 'pool'], 25);
        $this->lead(['source' => 'microsite'], 30); // sem dono nenhum

        $keys = $this->keys($coordinator);
        $this->assertNotContains('lead_in_centre', $keys, 'Quem distribui recebe #3, não #2.');

        $group = $this->group($coordinator, 'leads_unowned_24h');
        $this->assertNotNull($group);
        $this->assertSame(2, $group->count, 'A lead com 23 h não conta.');
        $this->assertSame('2 leads sem dono há mais de 24 h', $group->items[0]->title);
        $this->assertSame(route('leads.index', ['origin' => 'centro_lf']), $group->items[0]->url);
    }

    public function test_roles_without_the_lead_centre_get_nothing(): void
    {
        $this->lead(['source' => 'centro_lf', 'pool_state' => 'pool'], 30);

        foreach (['CreditTeamManager', 'Trainee', 'AcademyDirector'] as $role) {
            $user = $this->user($role);
            $this->assertNoItem($user, 'lead_in_centre', $role);
            $this->assertNoItem($user, 'leads_unowned_24h', $role);
        }
    }
}
