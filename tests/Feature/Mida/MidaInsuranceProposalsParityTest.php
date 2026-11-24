<?php

namespace Tests\Feature\Mida;

use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use App\Support\ReviewProposalsAccess;
use Illuminate\Support\Facades\DB;
use Tests\Feature\NeedsYou\NeedsYouTestCase;

/**
 * LF-1953 (André 23/11) — «as propostas que estamos a emitir» ia ao manual: a
 * Mida não tinha as propostas de seguros. list_insurance_proposals lista o
 * MESMO que «Rever Propostas» mostra a cada papel. A tabela papel → ramo de
 * ReviewProposalsAccess::visibleProposalsQuery é uma cópia do controlador:
 * este teste compara-a com a rota para cada papel, para não derivar.
 */
class MidaInsuranceProposalsParityTest extends NeedsYouTestCase
{
    /** @return list<int> */
    private function screenIds(User $viewer): array
    {
        $ids = null;
        $this->actingAs($viewer)->get(route('proposal.review', [
            'start_date' => now()->subYears(2)->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
        ]))
            ->assertOk()
            ->assertInertia(function ($page) use (&$ids) {
                $ids = collect($page->toArray()['props']['proposals'])->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            });

        return $ids;
    }

    private function tool(User $viewer, array $args = []): array
    {
        $result = app(MidaToolRegistry::class)->execute('list_insurance_proposals', $args + ['period' => 'tudo', 'status' => 'todas', 'limit' => 50], $viewer);
        $this->assertTrue($result['ok'] ?? false, json_encode($result));

        return json_decode($result['content'], true);
    }

    /** @return list<int> */
    private function toolIds(User $viewer): array
    {
        return collect($this->tool($viewer)['propostas'])->pluck('numero')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    /**
     * A row with only the columns the test cares about; every other NOT NULL
     * column without a default gets a neutral filler of its type (FK checks off).
     */
    private function insertWithRequired(string $table, array $values): int
    {
        foreach (DB::select('SELECT COLUMN_NAME c, DATA_TYPE t, IS_NULLABLE n, COLUMN_DEFAULT d, EXTRA e FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]) as $col) {
            if (array_key_exists($col->c, $values) || $col->n === 'YES' || $col->d !== null || str_contains((string) $col->e, 'auto_increment')) {
                continue;
            }
            $values[$col->c] = match (true) {
                in_array($col->t, ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'double', 'float'], true) => $col->c === 'id' ? null : 999999,
                in_array($col->t, ['date'], true) => now()->toDateString(),
                in_array($col->t, ['datetime', 'timestamp'], true) => now(),
                default => 'x',
            };
        }
        $values += ['created_at' => now(), 'updated_at' => now()];

        return (int) DB::table($table)->insertGetId(array_filter($values, fn ($v) => $v !== null));
    }

    /** A network with a director, a sub-director under him, consultants under both and one outside. */
    private function network(): array
    {
        $director = $this->user('TeamDirector');
        $junior = $this->user('JuniorDistrictDirector', ['supervisor_id' => $director->id]);
        $mine = $this->user('Consultant', ['supervisor_id' => $junior->id]);
        $outside = $this->user('Consultant');
        $ceo = $this->user('CEO');

        $p = fn (User $creator, array $extra = []) => Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $creator->id] + $extra)->id;

        return [
            'users' => compact('director', 'junior', 'mine', 'outside', 'ceo'),
            'proposals' => [
                'mine' => $p($mine),
                'assignedToMine' => $p($outside, ['assigned_id' => $mine->id]),
                'outside' => $p($outside),
                'junior' => $p($junior),
                'ceo' => $p($ceo),
                'credit' => Proposal::factory()->credit()->create(['creator_id' => $mine->id])->id,
            ],
        ];
    }

    public function test_every_role_with_a_branch_gets_exactly_the_review_screen_list(): void
    {
        ['users' => $u, 'proposals' => $p] = $this->network();
        $viewers = [
            'CEO' => $u['ceo'], 'TeamDirector' => $u['director'], 'JuniorDistrictDirector' => $u['junior'], 'Consultant' => $u['mine'],
            'Coordinator' => $this->user('Coordinator'), 'NationalCoordinator' => $this->user('NationalCoordinator'),
            'FinancialDirector' => $this->user('FinancialDirector'), 'AdministrativeCoordinator' => $this->user('AdministrativeCoordinator'),
            'CreditTeamManager' => $this->user('CreditTeamManager', ['supervisor_id' => $u['director']->id]),
        ];
        $this->assertEqualsCanonicalizing(array_values(array_diff(ReviewProposalsAccess::ROLES, ['Trainee'])), array_keys($viewers),
            'premissa: todos os papéis de ReviewProposalsAccess::ROLES (menos o Formando) estão neste teste');

        foreach ($viewers as $role => $viewer) {
            $screen = $this->screenIds($viewer);
            $this->assertSame($screen, $this->toolIds($viewer), "{$role}: a Mida e «Rever Propostas» têm de listar as mesmas propostas");
            $this->assertNotContains($p['credit'], $this->toolIds($viewer), "{$role}: crédito não é proposta de seguros");
        }

        // Premissas: o teste distingue os ramos (senão passava com «tudo para todos»).
        $this->assertSame(collect([$p['mine'], $p['assignedToMine']])->sort()->values()->all(), $this->toolIds($u['mine']));
        $this->assertContains($p['mine'], $this->toolIds($u['director']));
        $this->assertNotContains($p['outside'], $this->toolIds($u['director']));
        $this->assertContains($p['outside'], $this->toolIds($u['ceo']));
        $this->assertNotContains($p['ceo'], $this->toolIds($viewers['Coordinator']), 'ProductionScope: o coordenador não vê a produção pessoal do CEO');
    }

    public function test_trainee_and_credit_only_users_get_no_access(): void
    {
        $this->network();
        foreach ([$this->user('Trainee'), $this->user('Consultant', ['can_access_insurance' => false])] as $viewer) {
            $result = app(MidaToolRegistry::class)->execute('list_insurance_proposals', [], $viewer);
            $this->assertFalse($result['ok'] ?? true);
            $this->assertSame(0, ReviewProposalsAccess::visibleProposalsQuery($viewer)->count());
        }
    }

    public function test_the_tool_is_offered_exactly_to_who_opens_the_review_screen(): void
    {
        $names = fn (User $u) => collect(app(MidaToolRegistry::class)->definitionsForUser($u))->pluck('function.name')->all();
        $this->assertContains('list_insurance_proposals', $names($this->user('Consultant')));
        $this->assertNotContains('list_insurance_proposals', $names($this->user('Consultant', ['can_access_insurance' => false])), 'só-crédito: sem a área de seguros');
        $this->assertNotContains('list_insurance_proposals', $names($this->user('Trainee')));
        $this->assertNotContains('list_insurance_proposals', $names($this->user('MarketingDirector')));
    }

    public function test_coordinators_get_the_client_anonymised_and_cannot_search_by_client_name(): void
    {
        $consultant = $this->user('Consultant');
        $id = Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultant->id])->id;
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $ipId = $this->insertWithRequired('insurance_proposals', ['proposal_id' => $id]);
            $this->insertWithRequired('policyholders', ['insurance_proposal_id' => $ipId, 'name' => 'Maria Sintética Teste']);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $ceoRows = $this->tool($this->user('CEO'))['propostas'];
        $this->assertSame('Maria Sintética Teste', $ceoRows[0]['cliente'], 'premissa: o CEO vê o nome');
        $this->assertCount(1, $this->tool($this->user('CEO'), ['search' => 'Sintética'])['propostas']);

        $coordinator = $this->user('Coordinator');
        $this->assertSame(\App\Support\ClientIdentityScrubber::ANONYMOUS_CLIENT, $this->tool($coordinator)['propostas'][0]['cliente']);
        $this->assertCount(0, $this->tool($coordinator, ['search' => 'Sintética'])['propostas'], 'a pesquisa não pode revelar clientes a um coordenador');
    }

    public function test_pending_is_the_default_and_counts_by_status_cover_all_rows(): void
    {
        $consultant = $this->user('Consultant');
        Proposal::factory()->make(['business_sector_id' => 1])->getAttributes(); // the factory's pending status first (it takes the sector's first status)
        $pending = ProposalStatus::where('slug', 'insurance-pending-validation')->firstOrFail();
        $approved = new ProposalStatus();
        $approved->forceFill(['slug' => 'insurance-approved', 'name' => 'Aprovada', 'business_sector_id' => 1])->save();
        $pendingIds = [];
        foreach (range(1, 12) as $_) {
            $pendingIds[] = Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultant->id])->id;
        }
        $done = Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultant->id, 'proposal_status_id' => $approved->id])->id;

        $out = json_decode(app(MidaToolRegistry::class)->execute('list_insurance_proposals', [], $consultant)['content'], true);
        $this->assertSame(12, $out['total']);
        $this->assertSame(10, $out['returned'], 'limite por omissão 10; o total continua completo');
        $this->assertSame(['Pendente de Validação' => 12], $out['por_estado']);
        $this->assertNotContains($done, collect($out['propostas'])->pluck('numero')->all());
        $this->assertSame(route('proposal.review'), $out['link']);

        $all = json_decode(app(MidaToolRegistry::class)->execute('list_insurance_proposals', ['status' => 'todas'], $consultant)['content'], true);
        $this->assertSame(13, $all['total']);
        $this->assertSame(1, $all['por_estado']['Aprovada']);
        $byName = json_decode(app(MidaToolRegistry::class)->execute('list_insurance_proposals', ['status' => 'aprovada'], $consultant)['content'], true);
        $this->assertSame([$done], collect($byName['propostas'])->pluck('numero')->all());
    }

    /**
     * LF-1953 (Francisco on #1643, LOW): parity beyond «todas + tudo». The
     * default (pendentes, mes_atual) equals the screen's list restricted to
     * pending statuses and to this month plus older pending; the tool says
     * which filter it used, as the screen opens with every status.
     */
    public function test_the_default_filters_are_the_screen_list_restricted_and_say_so(): void
    {
        ['users' => $u, 'proposals' => $p] = $this->network();
        $approved = new ProposalStatus();
        $approved->forceFill(['slug' => 'insurance-approved', 'name' => 'Aprovada', 'business_sector_id' => 1])->save();
        DB::table('proposals')->where('id', $p['outside'])->update(['proposal_status_id' => $approved->id]);
        $oldPending = Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $u['ceo']->id, 'created_at' => now()->subMonths(3)])->id;
        $oldApproved = Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $u['ceo']->id, 'created_at' => now()->subMonths(3), 'proposal_status_id' => $approved->id])->id;

        $ceo = $u['ceo'];
        $screen = $this->screenIds($ceo);
        $this->assertContains($p['outside'], $screen, 'premissa: o ecrã mostra todos os estados');
        $this->assertContains($oldApproved, $screen);
        $pendingIds = \App\Models\ProposalStatus::insurancePendingIds();
        $screenPending = Proposal::whereIn('id', $screen)->whereIn('proposal_status_id', $pendingIds)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

        $default = app(MidaToolRegistry::class)->execute('list_insurance_proposals', ['limit' => 50], $ceo);
        $out = json_decode($default['content'], true);
        $this->assertSame(['estado' => 'pendentes', 'periodo' => 'mes_atual'], $out['filtro']);
        $ids = collect($out['propostas'])->pluck('numero')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $this->assertSame($screenPending, $ids, 'pendentes = o ecrã só com os estados pendentes (as antigas pendentes incluídas)');
        $this->assertContains($oldPending, $ids);
        $this->assertNotContains($p['outside'], $ids);

        $allMonth = json_decode(app(MidaToolRegistry::class)->execute('list_insurance_proposals', ['status' => 'todas', 'limit' => 50], $ceo)['content'], true);
        $this->assertSame(['estado' => 'todas', 'periodo' => 'mes_atual'], $allMonth['filtro']);
        $monthIds = collect($allMonth['propostas'])->pluck('numero')->map(fn ($id) => (int) $id)->all();
        $this->assertContains($p['outside'], $monthIds);
        $this->assertContains($oldPending, $monthIds, 'mes_atual inclui as pendentes de meses anteriores, como o ecrã');
        $this->assertNotContains($oldApproved, $monthIds, 'mas não as decididas de meses anteriores');
    }

    public function test_a_proposal_that_already_has_a_policy_is_not_in_emission(): void
    {
        $consultant = $this->user('Consultant');
        $emitted = Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultant->id])->id;
        $open = Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultant->id])->id;
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $this->insertWithRequired('policies', ['number' => 'SYN-1953', 'user_id' => $consultant->id, 'proposal_id' => $emitted]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $ids = collect($this->tool($consultant)['propostas'])->pluck('numero')->all();
        $this->assertSame([$open], $ids);
    }

    public function test_the_default_period_is_the_screen_default(): void
    {
        $consultant = $this->user('Consultant');
        Proposal::factory()->make(['business_sector_id' => 1])->getAttributes(); // the factory's pending status first (it takes the sector's first status)
        $pending = ProposalStatus::where('slug', 'insurance-pending-validation')->firstOrFail();
        $approved = new ProposalStatus();
        $approved->forceFill(['slug' => 'insurance-approved', 'name' => 'Aprovada', 'business_sector_id' => 1])->save();
        $oldPending = Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultant->id, 'created_at' => now()->subMonths(3)])->id;
        $oldDone = Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultant->id, 'proposal_status_id' => $approved->id, 'created_at' => now()->subMonths(3)])->id;
        $thisMonthDone = Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultant->id, 'proposal_status_id' => $approved->id])->id;

        $ids = collect(json_decode(app(MidaToolRegistry::class)->execute('list_insurance_proposals', ['status' => 'todas'], $consultant)['content'], true)['propostas'])->pluck('numero')->sort()->values()->all();
        $this->assertSame(collect([$oldPending, $thisMonthDone])->sort()->values()->all(), $ids, 'mês atual + pendentes antigas, como o ecrã sem datas');
        $this->assertNotContains($oldDone, $ids);
    }

    /**
     * LF-101159 (Francisco 24/11, DEV user 411: «22 … deste mês» while the screen showed 26):
     * the default total mixes this month's pending with older pending ones. The tool now
     * gives the split and the screen's own number.
     */
    public function test_the_default_total_comes_with_this_month_older_and_the_screens_number(): void
    {
        $consultant = $this->user('Consultant');
        Proposal::factory()->make(['business_sector_id' => 1])->getAttributes(); // the factory's pending status first
        $cancelled = new ProposalStatus();
        $cancelled->forceFill(['slug' => 'insurance-cancelled', 'name' => 'Cancelada', 'business_sector_id' => 1])->save();
        $approved = new ProposalStatus();
        $approved->forceFill(['slug' => 'insurance-approved', 'name' => 'Aprovada', 'business_sector_id' => 1])->save();
        $mk = fn (array $extra = []) => Proposal::factory()->create(['business_sector_id' => 1, 'creator_id' => $consultant->id] + $extra)->id;
        $mk(); $mk();                                                          // this month, pending
        $mk(['proposal_status_id' => $cancelled->id]);                         // this month, cancelled
        $issued = $mk(['proposal_status_id' => $approved->id]);                // this month, approved with a policy
        foreach (range(1, 3) as $_) {
            $mk(['created_at' => now()->subMonths(2)]);                        // older, still pending
        }
        $mk(['created_at' => now()->subMonths(2), 'proposal_status_id' => $approved->id]); // older, decided
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $this->insertWithRequired('policies', ['number' => 'SYN-101159', 'user_id' => $consultant->id, 'proposal_id' => $issued]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $out = json_decode(app(MidaToolRegistry::class)->execute('list_insurance_proposals', [], $consultant)['content'], true);
        $this->assertSame(5, $out['total']);
        $this->assertSame(['pendentes_deste_mes' => 2, 'pendentes_de_meses_anteriores' => 3, 'como_no_ecra' => 6], $out['contagens']);
        $this->assertStringContainsString('nunca diga «deste mês» para o total', $out['nota']);
        $screenDefault = json_decode(app(MidaToolRegistry::class)->execute('list_insurance_proposals', ['status' => 'todas'], $consultant)['content'], true);
        $this->assertSame($screenDefault['total'], $out['contagens']['como_no_ecra'], 'the screen default: this month in every state + older pending, no policy');

        $all = json_decode(app(MidaToolRegistry::class)->execute('list_insurance_proposals', ['period' => 'tudo'], $consultant)['content'], true);
        $this->assertArrayNotHasKey('contagens', $all, 'no split when the period is everything');

        // t40 a2 on #1685: «todas» or a named state is not a pending total: no split, no «N pendentes» note.
        foreach (['todas', 'cancelada'] as $state) {
            $other = json_decode(app(MidaToolRegistry::class)->execute('list_insurance_proposals', ['status' => $state], $consultant)['content'], true);
            $this->assertArrayNotHasKey('contagens', $other, $state);
            $this->assertStringNotContainsString('pendentes (X deste mês', $other['nota'], $state);
        }
    }
}
