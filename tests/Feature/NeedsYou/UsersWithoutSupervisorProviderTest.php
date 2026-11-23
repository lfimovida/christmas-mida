<?php

namespace Tests\Feature\NeedsYou;

use App\Http\Controllers\OrganogramaController;
use App\Services\NeedsYou\Providers\UsersWithoutSupervisorProvider;
use ReflectionMethod;

/** §6 — #16 users_without_supervisor: a mesma contagem que a árvore do organograma. */
class UsersWithoutSupervisorProviderTest extends NeedsYouTestCase
{
    private function unlinkedFromTree(): int
    {
        $method = new ReflectionMethod(OrganogramaController::class, 'buildTree');
        $method->setAccessible(true);

        return count($method->invoke(app(OrganogramaController::class))['unlinked']);
    }

    public function test_sql_count_equals_the_organograma_unlinked_list(): void
    {
        $ceo = $this->user('CEO');
        $td = $this->user('TeamDirector', ['supervisor_id' => $ceo->id]);
        $this->user('Consultant', ['supervisor_id' => $td->id]);

        $this->user('Consultant');                   // sem supervisor
        $this->user('Consultant');                   // sem supervisor
        $gone = $this->user('Inactive');             // inativo: não conta
        $this->user('Consultant', ['supervisor_id' => $gone->id]); // superior inativo = sem supervisor
        $this->user('Inactive');                     // inativo solto: não conta

        $this->assertSame(3, $this->unlinkedFromTree());
        $this->assertSame(3, UsersWithoutSupervisorProvider::count());

        $group = $this->group($ceo, 'users_without_supervisor');
        $this->assertNotNull($group);
        $this->assertSame(3, $group->count);
        $this->assertSame('3 pessoas sem supervisor no organograma', $group->items[0]->title);
        $this->assertSame(route('organograma.index'), $group->items[0]->url);

        $this->assertNotNull($this->group($this->user('FinancialDirector'), 'users_without_supervisor'));
    }

    public function test_roles_that_cannot_fix_it_for_the_whole_network_get_nothing(): void
    {
        $this->user('Consultant');
        foreach (['Consultant', 'NationalCoordinator', 'TeamDirector', 'CreditTeamManager'] as $role) {
            $this->assertNoItem($this->user($role), 'users_without_supervisor', $role);
        }
    }
}
