<?php

namespace Tests\Feature\NeedsYou;

use App\Models\RvsSync;

/** #18 rvs_sync_stale (Qd a: 2 dias). */
class RvsSyncStaleProviderTest extends NeedsYouTestCase
{
    public function test_stale_or_missing_sync_shows_for_the_rvs_roles_only(): void
    {
        $fd = $this->user('FinancialDirector');

        $group = $this->group($fd, 'rvs_sync_stale');
        $this->assertNotNull($group);
        $this->assertSame('Atualizar dados da Real Vida', $group->items[0]->title);
        $this->assertSame('Ainda sem nenhuma sincronização.', $group->items[0]->subtitle);
        $this->assertSame(route('rvs.sync'), $group->items[0]->url);

        $sync = RvsSync::create(['year' => 2026, 'month' => 10]);
        $this->rawUpdate('rvs_syncs', $sync->id, ['created_at' => now()->subDays(3)]);
        $this->assertSame('Última atualização há 3 dias.', $this->group($fd, 'rvs_sync_stale')?->items[0]->subtitle);

        $fresh = RvsSync::create(['year' => 2026, 'month' => 10]);
        $this->rawUpdate('rvs_syncs', $fresh->id, ['created_at' => now()->subDay()]);
        $this->assertNoItem($fd, 'rvs_sync_stale', 'Sincronizado ontem.');

        $this->rawUpdate('rvs_syncs', $fresh->id, ['created_at' => now()->subDays(5)]);
        $this->assertNotNull($this->group($this->user('CEO'), 'rvs_sync_stale'));
        foreach (['Consultant', 'AdministrativeCoordinator', 'CreditManager'] as $role) {
            $this->assertNoItem($this->user($role), 'rvs_sync_stale', $role);
        }
    }
}
