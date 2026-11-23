<?php

namespace Tests\Feature\NeedsYou;

use App\Models\Funding;
use App\Models\Proposal;
use App\Services\NeedsYou\Providers\DeedsToRegisterProvider;
use App\Support\RouteRoleGate;

/**
 * LF-1687 (C1 §3 linha 2) — deeds_to_register: a fila de /financeira/escriturados
 * (etapa «Escriturado» sem linha em fundings), para quem o `role:` da rota deixa
 * entrar. O Consultor, o SuperAdmin e a Super Gestora nunca o recebem.
 */
class DeedsToRegisterProviderTest extends NeedsYouTestCase
{
    public function test_counts_the_escriturados_queue_and_nothing_else(): void
    {
        $fd = $this->user('FinancialDirector');
        $this->assertNoItem($fd, 'deeds_to_register', 'Fila vazia: nada.');

        Proposal::factory()->credit()->create(['stage' => 'Escriturado']);
        Proposal::factory()->credit()->create(['stage' => 'Escriturado']);
        $registered = Proposal::factory()->credit()->create(['stage' => 'Escriturado']);
        Funding::create(['number' => 'F-1', 'deed_date' => now()->toDateString(), 'deed_amount' => 100000, 'proposal_id' => $registered->id]);
        Proposal::factory()->credit()->create(['stage' => 'Escrituras Agendada']);   // ainda não escriturado
        Proposal::factory()->credit()->create(['stage' => 'Cancelado']);

        $this->assertSame(2, DeedsToRegisterProvider::query()->count());

        $group = $this->group($fd, 'deeds_to_register');
        $this->assertNotNull($group);
        $this->assertSame(2, $group->count);
        $this->assertCount(1, $group->items, 'agregado: uma linha só');
        $this->assertSame('2 escrituras por marcar', $group->items[0]->title);
        $this->assertSame('Rever', $group->items[0]->actionLabel);
        $this->assertSame(route('financial.escriturados'), $group->items[0]->url);

        $this->assertSame(2, $this->group($this->user('CEO'), 'deeds_to_register')?->count, 'o CEO recebe a mesma fila');
    }

    public function test_only_the_route_roles_get_it(): void
    {
        Proposal::factory()->credit()->create(['stage' => 'Escriturado']);

        foreach (['CEO', 'FinancialDirector'] as $role) {
            $user = $this->user($role);
            $this->assertTrue(RouteRoleGate::allows($user, 'financial.escriturados'), "âncora: a rota abre a {$role}");
            $this->assertNotNull($this->group($user, 'deeds_to_register'), $role);
        }

        foreach (['Consultant', 'SuperAdmin', 'CreditManager', 'CreditTeamManager', 'OperationsDirector', 'AdministrativeCoordinator'] as $role) {
            $user = $this->user($role);
            $this->assertFalse(RouteRoleGate::allows($user, 'financial.escriturados'), "âncora: a rota recusa {$role}");
            $this->assertNoItem($user, 'deeds_to_register', $role);
        }
    }

    public function test_is_one_aggregate_query(): void
    {
        $fd = $this->user('FinancialDirector');
        foreach (range(1, 8) as $i) {
            Proposal::factory()->credit()->create(['stage' => 'Escriturado']);
        }

        $provider = new DeedsToRegisterProvider();
        $this->assertSame(1, $this->countQueries(fn () => $provider->collect($fd, 3)));
    }
}
