<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\InsuranceType;
use App\Models\Lead;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\RvsSnapshotReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1391 — the Diretor de Equipa and DDJ dashboards, pinned to their
 * definitions (docs/dashboards/de-ddj.md).
 *
 * Both roles get the consultant's dashboard (Pessoal · Leads · Cobranças) PLUS
 * a view of their hierarchy (Equipa). What this file fixes in place:
 *
 *   - Pessoal is the viewer's OWN production, on both roles, and nothing on it
 *     reaches the team. It is the same controller action and the same
 *     component the consultant gets, so the numbers are the consultant's
 *     numbers (tests/Feature/ConsultantDashboardNumbersTest.php owns the
 *     definitions themselves; here we only prove the team never leaks in).
 *   - Equipa covers the viewer's SUBTREE, not just their direct reports, and
 *     its totals equal the sum of the people on the rail.
 *   - A viewer with nobody under them gets an empty Equipa, not an error and
 *     not the company's numbers.
 *   - Leads and Cobranças are structure-wide for these roles and say so.
 *
 * The org chart here mirrors the shape found on dev: the DDJ has consultants
 * directly under him, and one of those consultants has a consultant of their
 * own — the person who used to be in no number on the tab.
 */
class TeamDashboardNumbersTest extends TestCase
{
    use RefreshDatabase;

    private User $ddj;
    private User $de;
    /** Directly under the DDJ. */
    private User $ddjConsultant;
    /** Under $ddjConsultant — two levels below the DDJ. */
    private User $grandchild;
    /** Directly under the DE. */
    private User $deConsultant;
    /** A Diretor de Equipa with nobody linked (3 of the 4 on dev). */
    private User $lonelyDe;
    /** Nobody's subordinate: must never be counted anywhere. */
    private User $stranger;

    private InsuranceType $type;
    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'TeamDirector', 'JuniorDistrictDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1,
            'name' => 'Vida Teste',
            'slug' => 'vida-teste',
            'rv_code' => 'VT',
        ]);

        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);

        foreach ([
            [1, 'insurance-approved', 'Aprovada'],
            [1, 'insurance-pending-validation', 'Pendente de Validação'],
            [1, 'insurance-refused', 'Recusada'],
            [2, 'funding-pending-validation', 'Pendente de Validação'],
        ] as [$sector, $slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill([
                    'slug' => $slug,
                    'name' => $name,
                    'business_sector_id' => $sector,
                ])->save();
            }
        }

        $this->ddj = $this->person('DDJ Teste', 'JuniorDistrictDirector');
        $this->de = $this->person('DE Teste', 'TeamDirector');
        $this->lonelyDe = $this->person('DE Sem Equipa', 'TeamDirector');
        $this->stranger = $this->person('Consultor Alheio', 'Consultant');

        $this->ddjConsultant = $this->person('Consultor do DDJ', 'Consultant', $this->ddj);
        $this->grandchild = $this->person('Consultor do Consultor', 'Consultant', $this->ddjConsultant);
        $this->deConsultant = $this->person('Consultor do DE', 'Consultant', $this->de);
    }

    private function person(string $name, string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function policy(User $owner, string $start, ?string $cancel = null, float $api = 100): Policy
    {
        static $n = 0;

        return Policy::create([
            'number' => '07/' . str_pad((string) ++$n, 6, '0', STR_PAD_LEFT),
            'start_date' => $start,
            'cancel_date' => $cancel,
            'is_reactivated' => false,
            'base_api' => $api,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
        ]);
    }

    private function money(float $expected): \Closure
    {
        return fn ($actual) => abs((float) $actual - $expected) < 0.005;
    }

    private function team(User $viewer, array $query = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($viewer)->get(route('dashboard.team', $query));
    }

    // -------------------------------------------------------------------
    // Pessoal — the consultant's dashboard, and only the viewer's own rows
    // -------------------------------------------------------------------

    public function test_pessoal_counts_only_the_viewers_own_production(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $this->policy($this->ddj, $thisMonth, null, 300);
        // Everything below must stay out of the DDJ's Pessoal tab.
        $this->policy($this->ddjConsultant, $thisMonth, null, 1000);
        $this->policy($this->grandchild, $thisMonth, null, 2000);
        $this->policy($this->stranger, $thisMonth, null, 4000);

        $this->actingAs($this->ddj)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Index')
                ->where('role', 'JuniorDistrictDirector')
                ->where('reference', 'people')
                ->where('resultados.policies.aprovadas', 1)
                ->where('resultados.api.current', $this->money(300.0))
                // The bar is the CONSULTANT threshold, whatever the viewer's
                // role: it is the one a wallet-unlock service actually reads.
                ->where('resultados.api.max', 20000)
                ->where('resultados.viewer_id', $this->ddj->id)
                ->where('resultados.production.insurance.yearly.' . (now()->month - 1), $this->money(300.0))
            );

        $this->policy($this->de, $thisMonth, null, 150);

        $this->actingAs($this->de)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('role', 'TeamDirector')
                ->where('reference', 'people')
                ->where('resultados.policies.aprovadas', 1)
                ->where('resultados.api.current', $this->money(150.0))
                ->where('resultados.viewer_id', $this->de->id)
            );
    }

    public function test_pessoal_credit_counters_follow_the_viewer_not_the_team(): void
    {
        $mine = Proposal::factory()->credit()->stage('Descontinuado')->create([
            'creator_id' => $this->de->id,
        ]);
        // The consultant's own process: the DE's Pessoal must not see it.
        Proposal::factory()->credit()->stage('Descontinuado')->create([
            'creator_id' => $this->deConsultant->id,
        ]);
        // Submitted by the consultant but the DE is Responsável: attribution is
        // assigned_id ?? creator_id, so this one IS the DE's.
        Proposal::factory()->credit()->stage('Cancelado')->create([
            'creator_id' => $this->deConsultant->id,
            'assigned_id' => $this->de->id,
        ]);

        $this->assertNotNull($mine->id);

        $this->actingAs($this->de)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.proposals_funding.descontinuados', 1)
                ->where('resultados.proposals_funding.cancelados', 1)
            );
    }

    // -------------------------------------------------------------------
    // Equipa — the whole subtree, and totals that add up
    // -------------------------------------------------------------------

    public function test_equipa_of_a_ddj_covers_the_whole_subtree_by_default(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $this->policy($this->ddjConsultant, $thisMonth, null, 500);
        // Two levels down. Before LF-1391 this policy was in no number on the
        // tab: the rail is direct reports and the tab opened in "Individual".
        $this->policy($this->grandchild, $thisMonth, null, 700);
        // The viewer's own production belongs to Pessoal, never to Equipa.
        $this->policy($this->ddj, $thisMonth, null, 900);
        $this->policy($this->stranger, $thisMonth, null, 4000);

        $this->team($this->ddj)->assertInertia(fn (Assert $page) => $page
            ->where('reference', 'team')
            ->where('role', 'JuniorDistrictDirector')
            // The rail is the direct reports — who the DDJ manages.
            ->where('resultados.team.members', function ($members) {
                $members = collect($members)->values()->all();

                return count($members) === 1 && $members[0]['id'] === $this->ddjConsultant->id;
            })
            // ...but the counters cover the subtree.
            ->where('resultados.team.scope', 'team')
            ->where('resultados.team.scope_available', true)
            ->where('resultados.team.scope_ids', function ($ids) {
                $ids = collect($ids)->all();

                return count($ids) === 2
                    && in_array($this->ddjConsultant->id, $ids, true)
                    && in_array($this->grandchild->id, $ids, true);
            })
            ->where('resultados.policies.aprovadas', 2)
            // The card says how many people it is carrying.
            ->where('resultados.team.members.0.team_size', 1)
            // Totals = sum of the people on the rail, each standing for their
            // branch: 500 + 700, and the DDJ's own 900 is not among them.
            ->where('resultados.teamProduction.seguros', function ($rows) {
                $rows = collect($rows)->values()->all();

                return count($rows) === 1 && abs((float) $rows[0]['value'] - 1200.0) < 0.005;
            })
        );
    }

    /**
     * The DE's half of the main fix, on a DE that can actually show it.
     *
     * Every other DE assertion in this file uses a FLAT team — the shape of
     * DE 14 on dev (`test_equipa_of_a_de_with_a_flat_team_counts_the
     * _consultants_and_names_no_structure`). On a flat team the subtree and
     * the direct reports are the same people, so none of them can tell
     * whether the subtree is being counted; before the #367 dropping the DE
     * from the per-role default left the whole file green while the DE
     * silently lost half the fix.
     *
     * Fixture modelled on the staging the browser validation ran against:
     * a Diretor de Equipa with TWO direct consultants, each of whom has a
     * consultant of their own (DE 15 → 136 → 228 and 44 → 119).
     */
    public function test_equipa_of_a_de_with_a_two_level_structure_opens_on_the_hierarchy(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $de = $this->person('DE com estrutura', 'TeamDirector');
        $directA = $this->person('Direto A', 'Consultant', $de);
        $deepA = $this->person('Fundo A', 'Consultant', $directA);
        $directB = $this->person('Direto B', 'Consultant', $de);
        $deepB = $this->person('Fundo B', 'Consultant', $directB);

        // Distinct powers of two, so any subset that is counted is readable
        // straight off the total.
        $this->policy($directA, $thisMonth, null, 100);
        $this->policy($deepA, $thisMonth, null, 200);
        $this->policy($directB, $thisMonth, null, 400);
        $this->policy($deepB, $thisMonth, null, 800);
        // The viewer's own production belongs to Pessoal, never to Equipa.
        $this->policy($de, $thisMonth, null, 1600);
        $this->policy($this->stranger, $thisMonth, null, 3200);

        // No query parameter at all: this is what the DE sees on arrival.
        $this->team($de)->assertInertia(fn (Assert $page) => $page
            ->where('resultados.team.scope', 'team')
            ->where('resultados.team.scope_available', true)
            // The rail stays on the two directs...
            ->where('resultados.team.members', function ($members) use ($directA, $directB) {
                $ids = collect($members)->pluck('id')->sort()->values()->all();

                return $ids === collect([$directA->id, $directB->id])->sort()->values()->all();
            })
            // ...and each says what it is carrying.
            ->where('resultados.team.members.0.team_size', 1)
            ->where('resultados.team.members.1.team_size', 1)
            // ...while the counters reach both deep consultants.
            ->where('resultados.team.scope_ids', function ($ids) use ($directA, $deepA, $directB, $deepB) {
                $ids = collect($ids)->sort()->values()->all();

                return $ids === collect([$directA->id, $deepA->id, $directB->id, $deepB->id])
                    ->sort()->values()->all();
            })
            ->where('resultados.policies.aprovadas', 4)
            // 100 + 200 + 400 + 800 — the viewer's 1600 is not in it.
            ->where('resultados.production.insurance.yearly.' . (now()->month - 1), $this->money(1500.0))
            ->where('resultados.teamProduction.seguros', function ($rows) {
                $rows = collect($rows)->values()->all();
                $total = array_sum(array_map(fn ($row) => (float) $row['value'], $rows));

                // Two rows, one per person on the rail, each standing for
                // their branch: 100+200 and 400+800.
                return count($rows) === 2 && abs($total - 1500.0) < 0.005;
            })
        );

        // LF-100305: o interruptor "Individual" foi retirado no #367. Um URL
        // antigo com team_scope=personal (favorito, link partilhado) já não
        // leva de volta aos diretos: a Equipa é sempre a estrutura.
        $this->team($de, ['team_scope' => 'personal'])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.scope', 'team')
                ->where('resultados.policies.aprovadas', 4)
                ->where('resultados.production.insurance.yearly.' . (now()->month - 1), $this->money(1500.0))
            );

        // O âmbito individual do próprio DE vive no separador Pessoal: os
        // 1600 dele e nada da estrutura.
        $this->actingAs($de)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reference', 'people')
                ->where('resultados.policies.aprovadas', 1)
                ->where('resultados.production.insurance.yearly.' . (now()->month - 1), $this->money(1600.0))
            );
    }

    /**
     * LF-100305 — o âmbito escolhe-se pelo SEPARADOR, não por parâmetro.
     *
     * Substitui o teste do modo "Individual" dentro da Equipa, que o #367
     * retirou de propósito: agora «Equipa» é sempre a estrutura e «Pessoal» é
     * só o próprio. Os dois lados são verificados com valores distintos
     * (1200 da estrutura, 900 do próprio), pelo que trocar as ações das duas
     * rotas, ou fazer um separador contar o que é do outro, fica vermelho.
     * O team_scope=personal que o Team.jsx antigo escrevia é ignorado.
     */
    public function test_equipa_and_pessoal_split_the_ddj_by_tab_not_by_parameter(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $this->policy($this->ddjConsultant, $thisMonth, null, 500);
        $this->policy($this->grandchild, $thisMonth, null, 700);
        $this->policy($this->ddj, $thisMonth, null, 900);

        foreach ([[], ['team_scope' => 'personal']] as $query) {
            $this->team($this->ddj, $query)->assertInertia(fn (Assert $page) => $page
                ->where('reference', 'team')
                ->where('resultados.team.scope', 'team')
                ->where('resultados.team.scope_ids', function ($ids) {
                    $ids = collect($ids)->sort()->values()->all();

                    return $ids === collect([$this->ddjConsultant->id, $this->grandchild->id])
                        ->sort()->values()->all();
                })
                ->where('resultados.policies.aprovadas', 2)
                ->where('resultados.production.insurance.yearly.' . (now()->month - 1), $this->money(1200.0))
            );

            $this->actingAs($this->ddj)->get(route('dashboard', $query))
                ->assertInertia(fn (Assert $page) => $page
                    ->where('reference', 'people')
                    ->where('resultados.policies.aprovadas', 1)
                    ->where('resultados.production.insurance.yearly.' . (now()->month - 1), $this->money(900.0))
                );
        }
    }

    /**
     * LF-100336 — um DE com uma equipa rasa (a forma do DE 14 em dev): o
     * carrossel são consultores e nenhum tem ninguém abaixo.
     *
     * Conta só os consultores (250; o 999 do próprio DE é do Pessoal) e diz
     * que não há estrutura a somar — scope_available=false, que é o que
     * esconde o chip «Inclui a estrutura» no gráfico e na lista.
     *
     * O nome antigo («is the same in both scopes») vinha do interruptor
     * Individual / Com equipa que o #367 tirou. O que sobra dos dois âmbitos
     * é só o parâmetro team_scope de URLs antigos, que tem de continuar a não
     * mudar nada.
     */
    public function test_equipa_of_a_de_with_a_flat_team_counts_the_consultants_and_names_no_structure(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $this->policy($this->deConsultant, $thisMonth, null, 250);
        $this->policy($this->de, $thisMonth, null, 999);

        // Sem parâmetro (o que o DE vê ao chegar) e com os dois valores que o
        // Team.jsx antigo escrevia: a mesma resposta nos três.
        foreach ([[], ['team_scope' => 'personal'], ['team_scope' => 'team']] as $query) {
            $this->team($this->de, $query)->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.scope', 'team')
                ->where('resultados.team.scope_available', false)
                ->where('resultados.team.scope_ids', [$this->deConsultant->id])
                ->where('resultados.policies.aprovadas', 1)
                ->where('resultados.teamProduction.seguros', function ($rows) {
                    $rows = collect($rows)->values()->all();

                    return count($rows) === 1 && abs((float) $rows[0]['value'] - 250.0) < 0.005;
                })
            );
        }
    }

    public function test_equipa_totals_equal_the_sum_of_the_members_shown(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $second = $this->person('Segundo Consultor do DDJ', 'Consultant', $this->ddj);

        $this->policy($this->ddjConsultant, $thisMonth, null, 120.5);
        $this->policy($this->grandchild, $thisMonth, null, 80.25);
        $this->policy($second, $thisMonth, null, 300.25);
        $this->policy($this->stranger, $thisMonth, null, 9999);

        $this->team($this->ddj)->assertInertia(fn (Assert $page) => $page
            ->where('resultados.policies.aprovadas', 3)
            ->where('resultados.teamProduction.seguros', function ($rows) {
                $rows = collect($rows)->values()->all();
                $total = array_sum(array_map(fn ($row) => (float) $row['value'], $rows));

                return count($rows) === 2 && abs($total - 501.0) < 0.005;
            })
            // The yearly chart is the same set of people.
            ->where('resultados.production.insurance.yearly.' . (now()->month - 1), $this->money(501.0))
        );
    }

    public function test_equipa_of_a_director_with_nobody_linked_is_empty_and_not_the_company(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $this->policy($this->stranger, $thisMonth, null, 4000);
        $this->policy($this->deConsultant, $thisMonth, null, 250);
        Funding::create([
            'number' => 'LFS.01.900',
            'deed_date' => $thisMonth,
            'deed_amount' => 150000,
            'user_id' => $this->stranger->id,
            'proposal_id' => null,
        ]);
        Proposal::factory()->credit()->stage('Descontinuado')->create([
            'creator_id' => $this->stranger->id,
        ]);

        $this->team($this->lonelyDe)->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.members', [])
                ->where('resultados.team.scope_ids', [])
                ->where('resultados.team.scope_available', false)
                ->where('resultados.policies.aprovadas', 0)
                ->where('resultados.policies.canceladas', 0)
                ->where('resultados.proposals_insurance.pendentes', 0)
                ->where('resultados.fundings.efetuadas', 0)
                ->where('resultados.proposals_funding.descontinuados', 0)
                ->where('resultados.proposals_funding.pendentes', 0)
                ->where('resultados.teamProduction.seguros', [])
                ->where('resultados.teamProduction.financiamentos', [])
                ->where('resultados.production.insurance.yearly', array_fill(0, 12, 0))
            );
    }

    /**
     * LF-100305 — depois do #367, a Equipa é a estrutura para QUALQUER papel,
     * e os separadores de rede (C's/DE's/DDJ's) continuam individuais.
     *
     * Substitui "the hierarchy default is only for the DE and the DDJ": já
     * não há default por papel (o defaultTeamScope() foi apagado no LF-100336)
     * — o controller decide só por `$networkRole === null`. O que fica a guardar:
     *
     *  - o CEO na /painel/equipa conta a estrutura inteira (40 + 60), também
     *    com o team_scope=personal de um URL antigo;
     *  - um Coordenador na /painel/des conta só os DE's (40), também com um
     *    team_scope=team escrito à mão — somar a subárvore aí puxaria pessoas
     *    de outros papéis e quebraria a disjunção entre separadores (LF-1374).
     *
     * A hierarquia é funda o bastante para os dois modos DISCORDAREM (1 vs 2),
     * senão as asserções valiam fosse qual fosse o âmbito.
     */
    public function test_equipa_is_the_structure_for_every_role_and_network_tabs_stay_individual(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('Coordinator', 'web');

        $ceo = $this->person('CEO Teste', 'CEO');
        $ceoDirector = $this->person('DE do CEO', 'TeamDirector', $ceo);
        $ceoConsultant = $this->person('Consultor do DE do CEO', 'Consultant', $ceoDirector);

        $this->policy($ceoDirector, $thisMonth, null, 40);
        $this->policy($ceoConsultant, $thisMonth, null, 60);

        foreach ([[], ['team_scope' => 'personal']] as $query) {
            $this->actingAs($ceo)->get(route('dashboard.team', $query))
                ->assertInertia(fn (Assert $page) => $page
                    ->where('reference', 'team')
                    ->where('resultados.team.scope', 'team')
                    ->where('resultados.team.scope_ids', function ($ids) use ($ceoDirector, $ceoConsultant) {
                        $ids = collect($ids)->sort()->values()->all();

                        return $ids === collect([$ceoDirector->id, $ceoConsultant->id])->sort()->values()->all();
                    })
                    ->where('resultados.policies.aprovadas', 2)
                );
        }

        $coordinator = $this->person('Coordenador Teste', 'Coordinator');
        $coordDirector = $this->person('DE do Coordenador', 'TeamDirector', $coordinator);
        $coordConsultant = $this->person('Consultor do DE do Coordenador', 'Consultant', $coordDirector);

        $this->policy($coordDirector, $thisMonth, null, 40);
        $this->policy($coordConsultant, $thisMonth, null, 60);

        // LF-100341: o separador DE's do Coordenador é a rede — todos os DE's
        // da empresa (os dois do setUp, o do CEO e o dele), sempre em âmbito
        // individual: o consultor abaixo de cada DE não entra.
        $allDirectors = collect([$this->de->id, $this->lonelyDe->id, $ceoDirector->id, $coordDirector->id])
            ->sort()->values()->all();

        foreach ([[], ['team_scope' => 'team']] as $query) {
            $this->actingAs($coordinator)->get(route('dashboard.des', $query))
                ->assertInertia(fn (Assert $page) => $page
                    ->where('reference', 'des')
                    ->where('resultados.team.scope', 'personal')
                    ->where('resultados.team.scope_ids', fn ($ids) => collect($ids)->map(fn ($id) => (int) $id)->sort()->values()->all()
                        === $allDirectors)
                    ->where('resultados.policies.aprovadas', 2)
                );
        }
    }

    /**
     * The tab warns about the short drill-through exactly when it is short —
     * and since LF-100264, a Diretor de Equipa with depth is no longer short.
     *
     * The counters here are built from the subtree. Until LF-100264 the lists
     * "Mais >>" opens were narrowed by ProposalsController with
     * `getTeamMembers() + self`, DIRECT reports only for a TeamDirector, so a
     * DE with depth read a card of N over a list of fewer (56 vs 27 in browser
     * validation) and the tab carried a warning. André's decision (20/10/2026):
     * for VIEWING a DE's team is the whole structure, so the destination now
     * narrows by getTeamViewScope() and the warning has nothing to announce.
     * It is still computed — it stays due wherever the counted set really does
     * outrun the list (VisibilityScopeTest pins the «rede inteira» case).
     */
    public function test_the_short_drill_through_is_announced_only_where_it_happens(): void
    {
        // A DE whose consultant has a consultant: the counters reach C2, and
        // so, now, does the list.
        $deep = $this->person('Consultor do Consultor do DE', 'Consultant', $this->deConsultant);
        $this->assertNotNull($deep->id);

        $this->team($this->de)->assertInertia(fn (Assert $page) => $page
            ->where('resultados.team.scope', 'team')
            ->where('resultados.team.scope_ids', function ($ids) use ($deep) {
                return in_array($deep->id, collect($ids)->all(), true);
            })
            ->where('resultados.team.drilldown_limited', false)
        );

        // (LF-100305: um team_scope=personal antigo é ignorado.)
        $this->team($this->de, ['team_scope' => 'personal'])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.scope', 'team')
                ->where('resultados.team.drilldown_limited', false)
            );

        // O DDJ is unaffected: getTeamMembers() is already the whole subtree
        // for that role, so card and list agree and the warning stays away.
        $this->team($this->ddj)->assertInertia(fn (Assert $page) => $page
            ->where('resultados.team.scope', 'team')
            ->where('resultados.team.scope_ids', function ($ids) {
                return in_array($this->grandchild->id, collect($ids)->all(), true);
            })
            ->where('resultados.team.drilldown_limited', false)
        );

        // A DE with a flat team: the two sets are identical, no warning.
        $this->team($this->lonelyDe)->assertInertia(fn (Assert $page) => $page
            ->where('resultados.team.drilldown_limited', false)
        );

        // And a role the destination list does not narrow at all must never be
        // warned — the CEO's branch in ProposalsController applies no team
        // intersection, so the counter and the list cannot disagree.
        Role::findOrCreate('CEO', 'web');
        $ceo = $this->person('CEO do Drill', 'CEO');
        $ceoDirector = $this->person('DE do CEO do Drill', 'TeamDirector', $ceo);
        $this->person('Consultor fundo do CEO', 'Consultant', $ceoDirector);

        $this->team($ceo)->assertInertia(fn (Assert $page) => $page
            ->where('resultados.team.scope', 'team')
            ->where('resultados.team.drilldown_limited', false)
        );
    }

    /**
     * The chip on the destination page describes the list it is actually on.
     *
     * "Mais >>" carries the ids the counters used; the destination intersects
     * them with getTeamMembers() and then labelled the result from the
     * REQUESTED ids, so a Diretor de Equipa read "3 consultores · Inclui as
     * respetivas equipas." over a list that had just excluded those teams. The
     * Equipa tab telling the truth is worth little if the page one click away
     * contradicts it.
     *
     * TeamFilterLabel already had the right sentence and its docblock already
     * promised the ids "the query actually used" — the caller was the one not
     * keeping the promise. Since LF-100264 the DE's list keeps the deep
     * consultant (VIEW scope = his whole structure), so the label flips to
     * "Inclui"; the effective-ids rule is pinned with an outsider instead.
     */
    public function test_the_destination_chip_describes_the_list_it_is_on(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $de = $this->person('DE da etiqueta', 'TeamDirector');
        $directA = $this->person('Direta A da etiqueta', 'Consultant', $de);
        $deepA = $this->person('Funda A da etiqueta', 'Consultant', $directA);
        $directB = $this->person('Direta B da etiqueta', 'Consultant', $de);

        $this->policy($directA, $thisMonth, null, 100);
        $this->policy($deepA, $thisMonth, null, 200);
        $this->policy($directB, $thisMonth, null, 400);

        // Exactly what the Equipa tab's "Mais >>" builds: the counted ids, plus
        // the carousel entries they grew from.
        $link = [
            'view' => 'policies',
            'user_ids' => implode(',', [$directA->id, $deepA->id, $directB->id]),
            'team_roots' => implode(',', [$directA->id, $directB->id]),
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => now()->endOfMonth()->toDateString(),
        ];

        // LF-100264: the DE's VIEW scope is his whole structure, so the deep
        // consultant stays on the list and the chip says the team came along.
        $this->actingAs($de)->get(route('proposal.review', $link))
            ->assertInertia(fn (Assert $page) => $page
                ->where('teamFilter.label', '2 consultores')
                ->where('teamFilter.note', 'Inclui as respetivas equipas.')
                // And what the page echoes back is what it filtered on.
                ->where('selectedUserIds', implode(',', [$directA->id, $deepA->id, $directB->id]))
            );

        // The chip still reads the EFFECTIVE ids: an id outside the DE's
        // structure is dropped from the list and from the label alike, so a
        // hand-typed URL cannot make the chip promise someone it does not show.
        $outsider = $this->stranger;
        $this->actingAs($de)->get(route('proposal.review', array_merge($link, [
            'user_ids' => implode(',', [$directA->id, $outsider->id]),
            'team_roots' => implode(',', [$directA->id, $outsider->id]),
        ])))
            ->assertInertia(fn (Assert $page) => $page
                ->where('teamFilter.label', '1 consultor')
                ->where('selectedUserIds', (string) $directA->id)
            );

        // O DDJ's drill-through really does include them, so there the sentence
        // must stay affirmative — the fix must not flip it for everybody.
        $link['user_ids'] = implode(',', [$this->ddjConsultant->id, $this->grandchild->id]);
        $link['team_roots'] = (string) $this->ddjConsultant->id;

        $this->actingAs($this->ddj)->get(route('proposal.review', $link))
            ->assertInertia(fn (Assert $page) => $page
                ->where('teamFilter.label', '1 consultor')
                ->where('teamFilter.note', 'Inclui a respetiva equipa.')
            );
    }

    /**
     * The only supervisor_id cycle this page can reach: the viewer supervising
     * themselves.
     *
     * subtreeByRoot() carries a depth cap and an "already seen" filter for
     * exactly this reason, and docs/dashboards/de-ddj.md claims the property.
     * The drill-through warning briefly broke it: it called getTeamMembers(),
     * which for a JuniorDistrictDirector is User::getAllSubordinates() — one
     * query per node, no cycle guard at all — so a single row turned a 0,14 s
     * page into 512 MB of recursion. The warning is now computed only for a
     * TeamDirector, where getTeamMembers() is getDirectSubordinates(): one
     * query, no recursion.
     *
     * WHY ONLY THE VIEWER. A cycle among the people BELOW the viewer cannot be
     * reached from here, and not by luck: closing a cycle requires the entry
     * node's supervisor to be inside the cycle, which is precisely what
     * detaches that node from the viewer's subordinates. Set supervisor_id = id
     * on a consultant and they stop being their director's subordinate at all —
     * the scope comes back empty and the block never runs (that behaviour has
     * its own test below). So the viewer supervising themselves is the whole
     * of the reachable surface, and this test is the whole of the tripwire.
     *
     * A regression here is a memory exhaustion, not an assertion — that is the
     * bug, not a flaw in the test. The limit is therefore pinned to a small
     * margin over what the suite is already using, because the failure MODE
     * matters as much as the failure: the container caps PHP at 512M
     * (Dockerfile:114), but a developer's and a CI runner's CLI usually has
     * memory_limit=-1, and unbounded the runaway recursion does not blow up —
     * it crawls. Measured at 30 minutes of silence and then a kill, which
     * reads as a broken runner rather than as a failing test. Bounded, it is
     * 75 seconds and a fatal error naming HasRelationships.php.
     *
     * Only this tab is covered, because only this tab claims the property:
     * Leads and Cobranças still walk getAllSubordinates() for a DDJ, with no
     * tripwire at all (LF-100264).
     */
    public function test_a_self_supervising_viewer_does_not_bring_down_the_equipa_tab(): void
    {
        // Relative, not a literal: the floor is whatever the suite has already
        // allocated by the time this test runs, so the margin cannot be eaten
        // by an unrelated test growing the baseline. 64 MB is far more than two
        // dashboard renders need and far less than an unguarded walk of a cycle
        // takes.
        $previousLimit = ini_get('memory_limit');
        // A bare integer is already bytes; a "B" suffix is not a multiplier PHP
        // knows and only earns a deprecation notice.
        ini_set('memory_limit', (string) (memory_get_usage(true) + 64 * 1024 * 1024));

        try {
            // O DDJ: the role whose getTeamMembers() is the unguarded
            // recursion. Supervising himself puts him among his own
            // subordinates, so the scope is not empty and the block runs.
            $this->ddj->forceFill(['supervisor_id' => $this->ddj->id])->save();

            // Non-empty scope is what makes the block run at all. LF-100342:
            // the Equipa reads ProductionStructure, where supervising yourself
            // gives you no parent — the DDJ is NOT among his own subordinates
            // any more; the real ones keep the scope non-empty.
            $this->team($this->ddj)
                ->assertStatus(200)
                ->assertInertia(fn (Assert $page) => $page
                    ->where('resultados.team.scope_ids', function ($ids) {
                        $ids = collect($ids)->all();

                        return in_array($this->ddjConsultant->id, $ids, true)
                            && !in_array($this->ddj->id, $ids, true);
                    })
                );

            // And the Diretor de Equipa, the role that actually computes the
            // warning: the block runs here and must still terminate. Since
            // LF-100264 it walks getTeamViewScope() = getAllSubordinates(),
            // which is why that walk now carries its own cycle guard.
            $this->de->forceFill(['supervisor_id' => $this->de->id])->save();

            $this->team($this->de)
                ->assertStatus(200)
                ->assertInertia(fn (Assert $page) => $page
                    ->where('resultados.team.scope_ids', function ($ids) {
                        $ids = collect($ids)->all();

                        return in_array($this->deConsultant->id, $ids, true)
                            && !in_array($this->de->id, $ids, true);
                    })
                );
        } finally {
            ini_set('memory_limit', $previousLimit);
        }
    }

    /**
     * A consultant who is their own supervisor vanishes from their director's
     * Equipa — silently, and taking their production with them.
     *
     * This is NOT a crash and NOT the cycle tripwire above; it is what those
     * two cases turned out to prove. `teamMembers()` is
     * `users.supervisor_id = viewer`, so writing `supervisor_id = id` on a
     * consultant removes them from their director's direct reports. The page
     * does not fail and says nothing: the director simply sees a smaller team,
     * fewer apólices and less production, with no way to tell why.
     *
     * Pre-existing and not fixed here — the same family as the hierarchy not
     * being configured at all (349 of 377 consultants on dev have no
     * supervisor_id). Recorded on LF-1414. Pinned so that whoever does fix it
     * can see this behaviour change on purpose rather than by accident.
     */
    public function test_a_self_supervising_member_disappears_from_the_equipa_with_their_production(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $this->policy($this->deConsultant, $thisMonth, null, 500);

        // Before: one consultant, his 500 API.
        $this->team($this->de)->assertInertia(fn (Assert $page) => $page
            ->where('resultados.team.members', function ($members) {
                return count(collect($members)->all()) === 1;
            })
            ->where('resultados.policies.aprovadas', 1)
            ->where('resultados.production.insurance.yearly.' . (now()->month - 1), $this->money(500.0))
        );

        $this->deConsultant->forceFill(['supervisor_id' => $this->deConsultant->id])->save();

        // After: gone, and so is the production. No error, no explanation.
        $this->team($this->de)
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.members', [])
                ->where('resultados.team.scope_ids', [])
                ->where('resultados.policies.aprovadas', 0)
                ->where('resultados.production.insurance.yearly', array_fill(0, 12, 0))
                // The carousel does explain that it is empty — it just cannot
                // know that somebody used to be there.
                ->where('resultados.team.scope_available', false)
            );
    }

    public function test_equipa_is_closed_to_roles_whose_dashboard_has_no_such_tab(): void
    {
        $this->actingAs($this->deConsultant)->get(route('dashboard.team'))
            ->assertRedirect(route('dashboard'));
    }

    public function test_picking_someone_narrows_the_tab_to_that_person_and_ignores_outsiders(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $second = $this->person('Segundo Consultor do DDJ', 'Consultant', $this->ddj);
        $this->policy($this->ddjConsultant, $thisMonth, null, 120);
        $this->policy($this->grandchild, $thisMonth, null, 80);
        $this->policy($second, $thisMonth, null, 300);

        $this->team($this->ddj, ['team_member' => $this->ddjConsultant->id])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.selected', $this->ddjConsultant->id)
                // Still "com equipa", so the pick carries their branch.
                ->where('resultados.policies.aprovadas', 2)
            );

        // An id outside the viewer's team falls back to "Todos" — it can never
        // be used to read someone else's numbers.
        $this->team($this->ddj, ['team_member' => $this->stranger->id])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.selected', null)
                ->where('resultados.policies.aprovadas', 3)
            );
    }

    // -------------------------------------------------------------------
    // Leads e Cobranças — structure-wide for these roles, and they say so
    // -------------------------------------------------------------------

    public function test_leads_of_a_director_cover_the_structure_and_name_it(): void
    {
        $lead = fn (User $owner) => Lead::create([
            'name' => 'Lead teste',
            'interest' => 'seguro',
            'status' => 'novo',
            'owner_id' => $owner->id,
            'assigned_consultant_id' => $owner->id,
        ]);

        $lead($this->ddj);
        $lead($this->ddjConsultant);
        $lead($this->grandchild);
        $lead($this->stranger);

        $this->actingAs($this->ddj)->get(route('dashboard.leads'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reference', 'leads')
                ->where('resultados.kpis.total', 3)
                ->where('resultados.scope_label', 'Tu e a tua equipa (3 pessoas)')
            );

        // A Diretor de Equipa with nobody under them sees only their own, and
        // the label stops promising a team.
        $lead($this->lonelyDe);

        $this->actingAs($this->lonelyDe)->get(route('dashboard.leads'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.kpis.total', 1)
                ->where('resultados.scope_label', 'Apenas as tuas leads')
            );
    }

    public function test_charges_of_a_director_cover_the_structure_and_say_whose_they_are(): void
    {
        $receipt = fn (User $owner, string $policyNumber) => RvsSnapshotReceipt::create([
            'report' => 'overdue',
            'policy_number' => $policyNumber,
            'owner_user_id' => $owner->id,
            'holder_name' => 'Titular',
            'premium_total' => 10,
            'due_date' => now()->subDays(45)->toDateString(),
            'days_overdue' => 45,
        ]);

        $receipt($this->ddj, '07/100001');
        $receipt($this->ddjConsultant, '07/100002');
        $receipt($this->grandchild, '07/100003');
        $receipt($this->stranger, '07/100009');

        // AtRiskPolicyService::scopeFor gives a DDJ their whole structure plus
        // themselves — three books here. The tooltips must say so instead of
        // claiming "só das apólices de que és consultor" (LF-1391).
        $this->actingAs($this->ddj)->get(route('dashboard.charges'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reference', 'charges')
                ->where('resultados.cards.overdue.policies', 3)
                // "3 pessoas" is the whole book — the DDJ and the two people
                // under him — so the label says "ao todo".
                ->where('resultados.scope_label', 'das apólices da tua carteira e das da tua equipa (3 pessoas ao todo)')
                ->where('resultados.can_sync', false)
            );

        // A director with nobody linked is back to the consultant's wording,
        // because that is what the scope actually is.
        $this->actingAs($this->lonelyDe)->get(route('dashboard.charges'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.cards.overdue.policies', 0)
                ->where('resultados.scope_label', 'só das apólices de que és consultor')
            );
    }

    public function test_charges_tab_is_closed_to_credit_only_directors(): void
    {
        $this->de->forceFill(['can_access_insurance' => false])->save();

        $this->actingAs($this->de)->get(route('dashboard.charges'))->assertNotFound();
    }
}
