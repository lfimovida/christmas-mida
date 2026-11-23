<?php

namespace Tests\Feature\Mida;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1943 — validação do Francisco no DEV (23/11): «Lista os meus 3 processos
 * mais recentes» → «Foram encontrados 334 processos; mostra-se 1.» Duas
 * causas: list_processes cortava aos N mais recentes ANTES de tirar os
 * retirados da Mida (ficava 1 de 3), e não tinha como pedir «os meus».
 */
class MidaListProcessesLatestTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->ceo = $this->user('CEO');
        $this->other = $this->user('Consultant');
    }

    private function user(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function process(string $number, string $updatedAt, array $attributes): Proposal
    {
        $status = ProposalStatus::where('slug', 'mida-latest')->first()
            ?? ProposalStatus::forceCreate(['slug' => 'mida-latest', 'name' => 'Recentes', 'business_sector_id' => 2]);
        $proposal = Proposal::create($attributes + ['business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'number' => $number, 'stage' => 'Documentos Aprovados', 'priority' => 'media']);
        FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'TestLatest', 'requested_capital' => 100000]);
        DB::table('proposals')->where('id', $proposal->id)->update(['updated_at' => $updatedAt]);

        return $proposal;
    }

    private function list(array $args): array
    {
        $result = app(MidaToolRegistry::class)->execute('list_processes', $args, $this->ceo);
        $this->assertTrue($result['ok'], $result['content'] ?? '');

        return json_decode($result['content'], true);
    }

    /** @return array<string, Proposal> five of the CEO's (two forms of «mine») and three newer of someone else's */
    private function fixture(): array
    {
        $p = [];
        foreach ([1, 2, 3, 4, 5] as $i) {
            // 1 is the newest. Odd: assigned to the CEO; even: unassigned and created by the CEO.
            $mine = $i % 2 ? ['assigned_id' => $this->ceo->id, 'creator_id' => $this->other->id] : ['assigned_id' => null, 'creator_id' => $this->ceo->id];
            $p["mine{$i}"] = $this->process("LFS.11.00{$i}", now()->subDays($i)->toDateTimeString(), $mine);
        }
        foreach ([1, 2, 3] as $i) {
            $p["other{$i}"] = $this->process("LFS.11.10{$i}", now()->subHours($i)->toDateTimeString(), ['assigned_id' => $this->other->id, 'creator_id' => $this->ceo->id]);
        }

        return $p;
    }

    public function test_my_three_latest_are_three_of_mine_newest_first(): void
    {
        $this->fixture();

        $data = $this->list(['mine' => true, 'limit' => 3]);

        $this->assertSame(['LFS.11.001', 'LFS.11.002', 'LFS.11.003'], array_column($data['processes'], 'number'));
        $this->assertSame(5, $data['total_matching'], 'only mine are counted: created by me but assigned to someone else is theirs');
    }

    public function test_without_mine_the_three_latest_of_everything_the_ceo_sees(): void
    {
        $this->fixture();

        $this->assertSame(['LFS.11.101', 'LFS.11.102', 'LFS.11.103'], array_column($this->list(['limit' => 3])['processes'], 'number'));
    }

    /**
     * Francisco's «mostra-se 1» (measured on DEV 23/11: the CEO's newest were «Recusado RGPD», which
     * get_process refuses to read): they no longer take places among the N newest, nor count.
     */
    public function test_rgpd_refused_processes_neither_take_places_nor_count(): void
    {
        $p = $this->fixture();
        Proposal::whereKey([$p['mine1']->id, $p['mine2']->id])->update(['stage' => 'Recusado RGPD']);
        DB::table('proposals')->whereIn('id', [$p['mine1']->id, $p['mine2']->id])->update(['updated_at' => now()]);

        $data = $this->list(['mine' => true, 'limit' => 3]);

        $this->assertSame(['LFS.11.003', 'LFS.11.004', 'LFS.11.005'], array_column($data['processes'], 'number'));
        $this->assertSame(3, $data['returned']);
        $this->assertSame(3, $data['total_matching'], 'the refused two are not counted among the listable');
        $this->assertSame(2, $data['rgpd_refused_not_listed'], 'but counted apart: /processos shows them in «Recusados RGPD»');
        $this->assertStringContainsString('Recusados RGPD', $data['rgpd_refused_note']);
    }

    /** t40 LOW-1 #1623: «quantos recusados RGPD tenho?» must not answer 0 while /processos shows the count. */
    public function test_asking_for_the_rgpd_refused_stage_gives_their_count_and_no_rows(): void
    {
        $p = $this->fixture();
        Proposal::whereKey([$p['mine1']->id, $p['mine2']->id, $p['other1']->id])->update(['stage' => 'Recusado RGPD']);

        $data = $this->list(['stage' => 'Recusado RGPD', 'mine' => true]);

        $this->assertSame([], $data['processes'], 'their data is never listed');
        $this->assertSame(0, $data['total_matching']);
        $this->assertSame(2, $data['rgpd_refused_not_listed'], 'mine only: the other user\'s refused one is not mine');
    }

    public function test_no_rgpd_count_when_none_match(): void
    {
        $this->fixture();

        $this->assertArrayNotHasKey('rgpd_refused_not_listed', $this->list(['mine' => true, 'limit' => 3]));
    }

    /**
     * t40 LOW-2 #1623: a first page (20) of newer processes the scan reads but the snapshot then drops.
     * Withdrawn and erased processes never reach the scan (the base query removes them), so the only
     * way here is a withdrawal landing between the page query and the snapshot: simulated by revoking
     * the 25 newest right after the first page is read. The scan must reach page two; a first-page-only
     * scan returns nothing.
     */
    public function test_the_scan_goes_past_a_first_page_the_snapshot_drops(): void
    {
        $this->fixture();
        $hidden = [];
        foreach (range(1, 25) as $i) {
            $hidden[] = $this->process(sprintf('LFS.11.9%02d', $i), now()->subMinutes($i)->toDateTimeString(),
                ['assigned_id' => $this->ceo->id, 'creator_id' => $this->ceo->id])->id;
        }
        app(\App\Services\Mida\MidaFragmentStore::class)->withdrawnProcessIds(); // configures the gate connection
        $gate = DB::connection('mida_lifecycle_gate');
        $pages = 0;
        $revoked = false;
        DB::listen(function ($query) use (&$pages, &$revoked, $gate, $hidden) {
            if ($revoked || $query->connectionName === 'mida_lifecycle_gate'
                || ! preg_match('/^select (?:[`"]?proposals[`"]?\.)?[`"]?id[`"]? from [`"]?proposals[`"]?/i', $query->sql)
                || ! str_contains($query->sql, 'limit 20')) {
                return;
            }
            $pages++;
            $revoked = true;
            foreach ($hidden as $id) {
                $gate->table('mida_process_lifecycles')->insert(['proposal_id' => $id, 'version' => 2, 'revoked' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        try {
            $data = $this->list(['mine' => true, 'limit' => 3]);
        } finally {
            $gate->table('mida_process_lifecycles')->whereIn('proposal_id', $hidden)->delete();
        }

        $this->assertTrue($revoked, 'the race fired after the first page');
        $this->assertSame(['LFS.11.001', 'LFS.11.002', 'LFS.11.003'], array_column($data['processes'], 'number'));
    }

    /** A process withdrawn from Mida stays out, and the list still fills up to the limit. */
    public function test_withdrawn_processes_stay_out_and_the_list_still_fills(): void
    {
        $p = $this->fixture();
        app(\App\Services\Mida\MidaFragmentStore::class)->withdrawnProcessIds(); // configures the gate connection
        $gate = DB::connection('mida_lifecycle_gate');
        $withdrawn = [$p['mine1']->id, $p['mine2']->id];
        foreach ($withdrawn as $id) {
            $gate->table('mida_process_lifecycles')->insert(['proposal_id' => $id, 'version' => 2, 'revoked' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        try {
            $this->assertSame(['LFS.11.003', 'LFS.11.004', 'LFS.11.005'], array_column($this->list(['mine' => true, 'limit' => 3])['processes'], 'number'));
        } finally {
            $gate->table('mida_process_lifecycles')->whereIn('proposal_id', $withdrawn)->delete();
        }
    }

    public function test_the_schema_offers_mine_and_says_how_to_ask_for_the_latest(): void
    {
        $defs = app(MidaToolRegistry::class)->definitionsForUser($this->ceo);
        $def = collect($defs)->first(fn ($d) => ($d['name'] ?? $d['function']['name'] ?? null) === 'list_processes');
        $this->assertNotNull($def, 'list_processes is offered to the CEO');
        $json = json_encode($def, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('"mine"', $json);
        $this->assertStringContainsString('os meus processos', $json);
        $this->assertStringContainsString('limit 3', $json);
    }
}
