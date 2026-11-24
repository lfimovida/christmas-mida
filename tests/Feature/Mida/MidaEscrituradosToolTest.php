<?php

namespace Tests\Feature\Mida;

use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1871 — Mida's list_escriturados is «Financeira › Escriturados»: the same
 * roles (CEO, Direção Financeira) and the same rows as the screen, because
 * both read EscrituradosListing. Other profiles get neither the tool nor data.
 */
class MidaEscrituradosToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'FinancialDirector', 'Consultant', 'CreditManager', 'RealEstateAgent', 'OperationsDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function process(string $number, string $stage = 'Escriturado', ?User $creator = null): Proposal
    {
        $status = \App\Models\ProposalStatus::where('slug', 'funding-deeded')->first();
        if (! $status) {
            $status = (new \App\Models\ProposalStatus())->forceFill(['slug' => 'funding-deeded', 'name' => 'Escriturado', 'business_sector_id' => 2]);
            $status->save();
        }
        $proposal = new Proposal();
        $proposal->forceFill(['business_sector_id' => 2, 'proposal_status_id' => $status->id, 'stage' => $stage, 'number' => $number, 'creator_id' => $creator?->id])->save();

        return $proposal;
    }

    /** Two pending, one already funded, one at another stage; fundings this month, 2 months ago and 14 months ago. */
    private function fixture(): array
    {
        $consultant = $this->user('Consultant');
        $pendingA = $this->process('LFS.01.001', 'Escriturado', $consultant);
        $pendingB = $this->process('LFS.01.002');
        $funded = $this->process('LFS.01.003');
        $this->process('LFS.01.004', 'Aprovado');
        $thisMonth = now()->startOfMonth()->addDays(2)->toDateString();
        $twoAgo = now()->startOfMonth()->subMonths(2)->addDays(4)->toDateString();
        $old = now()->startOfMonth()->subMonths(14)->toDateString();
        Funding::create(['number' => 'F-1', 'deed_date' => $thisMonth, 'deed_amount' => 150000.50, 'proposal_id' => $funded->id, 'user_id' => $consultant->id, 'commission_month' => (int) now()->month, 'commission_year' => (int) now()->year]);
        Funding::create(['number' => 'F-2', 'deed_date' => $thisMonth, 'deed_amount' => 50000, 'user_id' => $consultant->id]);
        Funding::create(['number' => 'F-3', 'deed_date' => $twoAgo, 'deed_amount' => 80000]);
        Funding::create(['number' => 'F-OLD', 'deed_date' => $old, 'deed_amount' => 1]);

        return compact('consultant', 'pendingA', 'pendingB', 'funded', 'thisMonth', 'twoAgo');
    }

    private function names(User $user): array
    {
        return array_map(fn ($d) => $d['function']['name'], app(MidaToolRegistry::class)->definitionsForUser($user));
    }

    private function listEscriturados(User $user, array $args = []): array
    {
        $result = app(MidaToolRegistry::class)->execute('list_escriturados', $args, $user);
        $this->assertTrue($result['ok'], $result['content']);

        return json_decode($result['content'], true);
    }

    public function test_the_ceo_and_the_financial_director_see_what_the_screen_shows(): void
    {
        $f = $this->fixture();
        foreach (['CEO', 'FinancialDirector'] as $role) {
            $user = $this->user($role);
            $this->assertContains('list_escriturados', $this->names($user), $role);

            $props = $this->actingAs($user)->get('/financeira/escriturados')->assertOk()->viewData('page')['props'];
            $data = $this->listEscriturados($user);

            $screenPending = collect($props['proposals'])->pluck('number')->sort()->values()->all();
            $this->assertSame(['LFS.01.001', 'LFS.01.002'], $screenPending, 'fixture: the screen lists the two pending');
            $this->assertSame($screenPending, collect($data['por_escriturar']['items'])->pluck('number')->sort()->values()->all(), $role);
            $this->assertSame(2, $data['por_escriturar']['total']);
            $byNumber = collect($data['por_escriturar']['items'])->keyBy('number');
            $this->assertSame($f['consultant']->name, $byNumber['LFS.01.001']['creator']);

            // Months: the screen's folders inside Mida's default 12-month window.
            $screenMonths = collect($props['deededByMonth'])
                ->filter(fn ($m) => sprintf('%04d-%02d', $m['year'], $m['month']) >= now()->startOfMonth()->subMonths(11)->format('Y-m'))
                ->map(fn ($m) => ['month' => sprintf('%04d-%02d', $m['year'], $m['month']), 'count' => $m['count'], 'total' => round($m['total'], 2)])
                ->values()->all();
            $this->assertCount(3, $props['deededByMonth'], 'fixture: the screen has three folders, one older than 12 months');
            $mida = array_map(fn ($m) => ['month' => $m['month'], 'count' => $m['count'], 'total' => (float) $m['total']], $data['escriturados_por_mes']);
            $this->assertSame($screenMonths, $mida, $role);
            $this->assertSame(200000.5, (float) $data['escriturados_por_mes'][0]['total']);
            $this->assertArrayNotHasKey('items', $data, 'without month only the folders');
        }
    }

    public function test_a_month_lists_each_deed_like_the_screen_folder(): void
    {
        $f = $this->fixture();
        $fd = $this->user('FinancialDirector');
        $data = $this->listEscriturados($fd, ['year' => (int) now()->year, 'month' => (int) now()->month]);

        $this->assertSame([['month' => now()->format('Y-m'), 'count' => 2, 'total' => 200000.5]], array_map(fn ($m) => ['month' => $m['month'], 'count' => $m['count'], 'total' => (float) $m['total']], $data['escriturados_por_mes']));
        $items = collect($data['items'])->keyBy('number');
        $this->assertSame(['F-1', 'F-2'], $items->keys()->sort()->values()->all());
        $this->assertSame($f['consultant']->name, $items['F-1']['consultant']);
        $this->assertSame($f['thisMonth'], $items['F-1']['deed_date']);
        $this->assertSame(150000.5, (float) $items['F-1']['deed_amount']);
        $this->assertSame(now()->format('Y-m'), $items['F-1']['commission_month']);
        $this->assertNull($items['F-2']['commission_month']);

        $pendingOnly = $this->listEscriturados($fd, ['pending_only' => true]);
        $this->assertArrayNotHasKey('escriturados_por_mes', $pendingOnly);
        $this->assertSame(2, $pendingOnly['por_escriturar']['total']);
    }

    public function test_a_month_without_a_year_is_refused(): void
    {
        $result = app(MidaToolRegistry::class)->execute('list_escriturados', ['month' => 3], $this->user('CEO'));
        $this->assertFalse($result['ok']);
    }

    public function test_other_profiles_get_neither_the_tool_nor_the_rows(): void
    {
        $this->fixture();
        foreach (['Consultant', 'CreditManager', 'RealEstateAgent', 'OperationsDirector'] as $role) {
            $user = $this->user($role);
            $screen = $this->actingAs($user)->get('/financeira/escriturados');
            $this->assertContains($screen->status(), [302, 403], $role.': the screen refuses (role middleware redirects)');
            $this->assertStringNotContainsString('LFS.01.001', (string) $screen->getContent(), $role);
            $this->assertNotContains('list_escriturados', $this->names($user), $role);
            $result = app(MidaToolRegistry::class)->execute('list_escriturados', [], $user);
            $this->assertFalse($result['ok'], $role);
            $this->assertStringNotContainsString('LFS.01.001', $result['content'], $role);
            $this->assertStringNotContainsString('F-1', $result['content'], $role);
        }
    }

    public function test_a_process_withdrawn_from_mida_is_left_out(): void
    {
        $f = $this->fixture();
        $store = app(\App\Services\Mida\MidaFragmentStore::class);
        $store->withdrawnProcessIds();
        $gate = DB::connection('mida_lifecycle_gate');
        $rows = [$f['pendingA']->id, $f['funded']->id];
        foreach ($rows as $id) {
            $gate->table('mida_process_lifecycles')->insert(['proposal_id' => $id, 'version' => 2, 'revoked' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        try {
            $this->assertEqualsCanonicalizing($rows, $store->withdrawnProcessIds($rows), 'fixture: really withdrawn');
            $data = $this->listEscriturados($this->user('CEO'), ['year' => (int) now()->year, 'month' => (int) now()->month]);

            $this->assertSame(['LFS.01.002'], collect($data['por_escriturar']['items'])->pluck('number')->all());
            $this->assertSame(['F-2'], collect($data['items'])->pluck('number')->all(), 'the withdrawn process\'s funding is out; a funding without a process stays');
            $this->assertSame(50000.0, (float) $data['escriturados_por_mes'][0]['total']);
        } finally {
            $gate->table('mida_process_lifecycles')->whereIn('proposal_id', $rows)->delete();
        }
    }
}
