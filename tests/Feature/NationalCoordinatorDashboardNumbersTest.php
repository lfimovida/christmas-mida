<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1374 — the Coordenador Nacional's dashboard, pinned to its definition
 * (docs/dashboards/coordenador-nacional.md).
 *
 * Two coordinators, deliberately with different org-chart branches (one
 * consultant reports to each, one reports to nobody), because the whole point
 * is that the C's / DE's / DDJ's tabs must NOT depend on the branch: both
 * read the same company-wide figures, and each reads their own Pessoal.
 */
class NationalCoordinatorDashboardNumbersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Planted in every client record so the payload can be searched for it.
     *
     * Distinctive strings, not realistic ones: the assertion walks the whole
     * props tree and fails on any string containing one of these, so they must
     * not collide with anything the page legitimately says.
     */
    private const CLIENT_NAME = 'Tomador Confidencial';
    private const CLIENT_NIF = '249876543';
    private const CLIENT_CC = 'CC12345678ZZ9';
    private const CLIENT_EMAIL = 'tomador.confidencial@invalid.example';
    private const CLIENT_PHONE = '919876543';
    private const CLIENT_ADDRESS = 'Rua Confidencial 42';
    private const CLIENT_HEALTH = 'Hipertensao arterial cronica';
    private const INSURED_NAME = 'Pessoa Segura Confidencial';

    /** Every one of them, for the recursive sweep. */
    private const PLANTED = [
        self::CLIENT_NAME, self::CLIENT_NIF, self::CLIENT_CC, self::CLIENT_EMAIL,
        self::CLIENT_PHONE, self::CLIENT_ADDRESS, self::CLIENT_HEALTH, self::INSURED_NAME,
    ];

    private User $nc1;
    private User $nc2;
    private User $c1;   // consultant under nc1
    private User $c2;   // consultant under nobody
    private User $c3;   // consultant under nc2
    private User $de;   // Diretor de Equipa, under nobody
    private User $ddj;  // Diretor Distrital Júnior, under nc1
    private InsuranceType $type;
    private PolicyStatus $active;
    private PolicyStatus $cancelled;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['NationalCoordinator', 'Coordinator', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'CEO'] as $role) {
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
        $this->cancelled = PolicyStatus::firstWhere('slug', 'cancelled')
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

        $this->nc1 = $this->user('Coordenadora Nacional A', 'NationalCoordinator');
        $this->nc2 = $this->user('Coordenador Nacional B', 'NationalCoordinator');

        $this->c1 = $this->user('Consultor Um', 'Consultant', $this->nc1);
        $this->c2 = $this->user('Consultora Dois', 'Consultant');
        $this->c3 = $this->user('Consultor Três', 'Consultant', $this->nc2);
        $this->de = $this->user('Diretora de Equipa', 'TeamDirector');
        $this->ddj = $this->user('Diretor Distrital', 'JuniorDistrictDirector', $this->nc1);
    }

    private function user(string $name, string $role, ?User $supervisor = null): User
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
            // The client's identity: what a coordinator must never receive.
            'holder_name' => self::CLIENT_NAME,
            'taxpayer_number' => self::CLIENT_NIF,
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
        ]);
    }

    /**
     * A real insurance proposal with a full client record behind it.
     *
     * Heavier than the rest of the fixtures on purpose: the worst leak in this
     * PR was on the proposal detail, where the payload carried the holder's
     * citizen card, birth date, address, phone, email and health issues plus
     * every insured person's name and NIF — none of which exists unless the
     * record is really there.
     */
    private function insuranceProposalWithClient(User $creator): Proposal
    {
        $proposal = Proposal::factory()->insurance()->create([
            'creator_id' => $creator->id,
            'proposal_status_id' => ProposalStatus::where('slug', 'insurance-pending-validation')->value('id'),
        ]);

        // forceCreate: these reference tables guard every attribute.
        $splitting = \App\Models\PaymentSplitting::firstWhere('name', 'Anual')
            ?? \App\Models\PaymentSplitting::forceCreate(['name' => 'Anual', 'order' => 1]);
        $gender = \App\Models\Gender::firstWhere('name', 'Feminino')
            ?? \App\Models\Gender::forceCreate(['name' => 'Feminino']);

        $insurance = \App\Models\InsuranceProposal::forceCreate([
            'proposal_id' => $proposal->id,
            'insurance_type_id' => $this->type->id,
            'policyholder_first_insured' => false,
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => $splitting->id,
        ]);

        $person = [
            'taxpayer_number' => self::CLIENT_NIF,
            'citizen_card' => self::CLIENT_CC,
            'citizen_card_expiration' => '2030-01-01',
            'birth_date' => '1980-05-04',
            'citizenship' => 'Portuguesa',
            'gender_id' => $gender->id,
            'email' => self::CLIENT_EMAIL,
            'phone_number' => self::CLIENT_PHONE,
            'address' => self::CLIENT_ADDRESS,
            'zip_code' => '1000-001',
            'marital_status' => 'Casado',
            'profession' => 'Engenheira',
            'weight' => '70',
            'height' => '170',
            'health_issues' => self::CLIENT_HEALTH,
            'insurance_proposal_id' => $insurance->id,
        ];

        \App\Models\Policyholder::forceCreate(array_merge($person, ['name' => self::CLIENT_NAME]));

        // family_relationship is a lookup table, like gender: the detail page
        // loads both onto every insured person, and they must survive the
        // scrub (LOOKUP_KEYS) while the person's own fields do not.
        $relationship = \App\Models\FamilyRelationship::firstWhere('name', 'Cônjuge')
            ?? \App\Models\FamilyRelationship::forceCreate(['name' => 'Cônjuge', 'rv_code' => 2]);

        \App\Models\InsuredPerson::forceCreate(array_merge($person, [
            'name' => self::INSURED_NAME,
            'family_relationship_id' => $relationship->id,
        ]));

        return $proposal;
    }

    /**
     * Fail on ANY string anywhere in the props that contains planted client
     * data — not on a list of field names.
     *
     * A field-name allowlist is exactly what let `client_name` through the
     * first version of this fix: it is a flattened copy of the holder's name,
     * written onto every row of the list for the search box, and the strip did
     * not know the key existed. A sweep of the whole tree cannot be out of date
     * in that way, and it reports WHERE it found it.
     */
    private function assertNoClientIdentity(array $props, string $where): void
    {
        $found = [];

        $walk = function ($node, string $path) use (&$walk, &$found) {
            if (is_array($node)) {
                foreach ($node as $key => $value) {
                    $walk($value, $path === '' ? (string) $key : "{$path}.{$key}");
                }

                return;
            }

            if (!is_string($node) && !is_numeric($node)) {
                return;
            }

            foreach (self::PLANTED as $secret) {
                if (str_contains((string) $node, $secret)) {
                    $found[] = "{$path} = " . (string) $node;
                }
            }
        };

        $walk($props, '');

        $this->assertSame([], $found, "{$where}: dados do cliente no payload do coordenador");
    }

    private function deed(User $owner, string $date, float $amount, ?Proposal $process = null): Funding
    {
        static $n = 0;

        return Funding::create([
            'number' => 'LFS.01.' . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT),
            'deed_date' => $date,
            'deed_amount' => $amount,
            'user_id' => $owner->id,
            'proposal_id' => $process?->id,
        ]);
    }

    private function creditProcess(User $responsible, string $stage, array $attributes = []): Proposal
    {
        return Proposal::factory()->credit()->stage($stage)->create(array_merge([
            'creator_id' => $responsible->id,
        ], $attributes));
    }

    /**
     * The network fixture: production spread over consultants with three
     * different supervisors, a DE and a DDJ, plus the coordinators' own.
     *
     * @return array<string, mixed> the expected company-wide figures
     */
    private function seedNetwork(): array
    {
        $thisMonth = now()->startOfMonth()->addDays(3);
        $lastYear = now()->subYear()->startOfMonth()->toDateString();

        // Consultants — this month: c1 100 + 200, c2 300; c2 also has one
        // cancelled this month (Real Vida shape: status still active) and c3
        // has last year's policy (all-time only).
        $this->policy($this->c1, $thisMonth->toDateString(), null, 100);
        $this->policy($this->c1, $thisMonth->toDateString(), null, 200);
        $this->policy($this->c2, $thisMonth->toDateString(), null, 300);
        $this->policy($this->c2, $lastYear, $thisMonth->toDateString(), 999);
        $this->policy($this->c3, $lastYear, null, 50);

        // DE and DDJ — their OWN policies, which the C's tab must not count.
        $this->policy($this->de, $thisMonth->toDateString(), null, 40);
        $this->policy($this->ddj, $thisMonth->toDateString(), null, 25);

        // The coordinators' own production — Pessoal only, never in the network tabs.
        $this->policy($this->nc1, $thisMonth->toDateString(), null, 1000);
        $this->policy($this->nc2, $thisMonth->toDateString(), null, 10);
        $this->policy($this->nc2, $thisMonth->toDateString(), null, 20);

        // Credit — c2: deeded and registered; c1: deeded but not registered;
        // c3: one scheduled and one discontinued; ddj: one deed of his own.
        $registered = $this->creditProcess($this->c2, 'Escriturado', ['escriturado_at' => $thisMonth]);
        $this->deed($this->c2, $thisMonth->toDateString(), 150000, $registered);
        $this->creditProcess($this->c1, 'Escriturado', ['escriturado_at' => $thisMonth]);
        $this->creditProcess($this->c3, 'Escrituras Agendada');
        $this->creditProcess($this->c3, 'Descontinuado');
        $this->deed($this->ddj, $thisMonth->toDateString(), 80000);
        $this->deed($this->nc1, $thisMonth->toDateString(), 50000);

        return [
            'cs' => [
                'members' => [$this->c1->id, $this->c2->id, $this->c3->id],
                'aprovadas_month' => 3,
                'aprovadas_all' => 4,
                'canceladas' => 1,
                'api_month' => 600.0,
                'efetuadas' => 1,
                'aguardam_registo' => 1,
                'agendadas' => 1,
                'escriturados' => 2,
                'descontinuados' => 1,
                'pendentes' => 1,
                'deed_month' => 150000.0,
            ],
            'des' => ['members' => [$this->de->id], 'aprovadas_month' => 1, 'api_month' => 40.0],
            'ddjs' => ['members' => [$this->ddj->id], 'aprovadas_month' => 1, 'api_month' => 25.0, 'deed_month' => 80000.0],
        ];
    }

    private function tab(User $viewer, string $route, array $query = []): TestResponse
    {
        return $this->actingAs($viewer)->get(route($route, $query));
    }

    /** A regional Coordinator whose branch is c2 — a coordinator who still opens «Rever Propostas». */
    private function regionalCoordinatorOverC2(): User
    {
        $regional = $this->user('Coordenador Regional', 'Coordinator');
        $this->c2->forceFill(['supervisor_id' => $regional->id])->save();

        return $regional;
    }

    private function props(TestResponse $response): array
    {
        return $response->viewData('page')['props'];
    }

    private function money(float $expected): \Closure
    {
        return fn ($actual) => abs((float) $actual - $expected) < 0.005;
    }

    /** The same set of ids, whatever order the rail (by name) put them in. */
    private function sameIds(array $expected): \Closure
    {
        sort($expected);

        return fn ($actual) => collect($actual)->map(fn ($id) => (int) $id)->sort()->values()->all() === $expected;
    }

    // -------------------------------------------------------------------
    // Pessoal — each coordinator's own production
    // -------------------------------------------------------------------

    public function test_each_coordinator_lands_on_their_own_pessoal(): void
    {
        $this->seedNetwork();
        $month = now()->month - 1;

        $this->tab($this->nc1, 'dashboard')->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/Index')
            ->where('role', 'NationalCoordinator')
            ->where('reference', 'people')
            ->where('resultados.viewer_id', $this->nc1->id)
            ->where('resultados.policies.aprovadas', 1)
            ->where('resultados.api.current', $this->money(1000.0))
            ->where('resultados.funding.current', $this->money(50000.0))
            ->where('resultados.fundings.efetuadas', 1)
            ->where('resultados.production.insurance.yearly.' . $month, $this->money(1000.0))
            // The podium compares the whole sales network; a coordinator is
            // never in it, but reads it.
            ->where('resultados.topWorkers.scope_label', 'Toda a rede comercial')
        );

        $this->tab($this->nc2, 'dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('role', 'NationalCoordinator')
            ->where('reference', 'people')
            ->where('resultados.viewer_id', $this->nc2->id)
            ->where('resultados.policies.aprovadas', 2)
            ->where('resultados.api.current', $this->money(30.0))
            ->where('resultados.funding.current', $this->money(0.0))
            ->where('resultados.fundings.efetuadas', 0)
        );
    }

    // -------------------------------------------------------------------
    // C's / DE's / DDJ's — the whole network, identical for both
    // -------------------------------------------------------------------

    public function test_the_cs_tab_counts_every_consultant_in_the_company(): void
    {
        $expected = $this->seedNetwork()['cs'];
        $month = now()->month - 1;

        foreach ([$this->nc1, $this->nc2] as $viewer) {
            $this->tab($viewer, 'dashboard.cs')->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Index')
                ->where('role', 'NationalCoordinator')
                ->where('reference', 'cs')
                ->where('resultados.team.network', true)
                ->where('resultados.team.members_noun', 'consultores')
                // What the "Mais >>" link sends instead of every id.
                ->where('resultados.team.network_role', 'Consultant')
                ->has('resultados.team.members', 3)
                // Ordered by name on the rail; the ids are what matter here.
                ->where('resultados.team.scope_ids', $this->sameIds($expected['members']))
                ->where('resultados.team.roots', $this->sameIds($expected['members']))
                ->where('resultados.policies.aprovadas', $expected['aprovadas_month'])
                ->where('resultados.policies.canceladas', $expected['canceladas'])
                ->where('resultados.production.insurance.yearly.' . $month, $this->money($expected['api_month']))
                ->where('resultados.fundings.efetuadas', $expected['efetuadas'])
                ->where('resultados.fundings.aguardam_registo', $expected['aguardam_registo'])
                ->where('resultados.fundings.aguardam_registo_route', null)
                ->where('resultados.fundings.agendadas', $expected['agendadas'])
                ->where('resultados.proposals_funding.escriturados', $expected['escriturados'])
                ->where('resultados.proposals_funding.descontinuados', $expected['descontinuados'])
                ->where('resultados.proposals_funding.pendentes', $expected['pendentes'])
                ->where('resultados.production.funding.yearly.' . $month, $this->money($expected['deed_month']))
            );

            $this->tab($viewer, 'dashboard.cs', ['period' => 'all'])->assertInertia(fn (Assert $page) => $page
                ->where('resultados.policies.aprovadas', $expected['aprovadas_all'])
            );
        }
    }

    public function test_both_coordinators_read_byte_identical_network_payloads(): void
    {
        $this->seedNetwork();

        foreach (['dashboard.cs', 'dashboard.des', 'dashboard.ddjs'] as $route) {
            $a = $this->props($this->tab($this->nc1, $route))['resultados'];
            $b = $this->props($this->tab($this->nc2, $route))['resultados'];

            $this->assertSame($a, $b, "{$route}: the two coordinators see different network numbers");
        }
    }

    public function test_the_des_and_ddjs_tabs_list_every_holder_of_the_role(): void
    {
        $expected = $this->seedNetwork();
        $month = now()->month - 1;

        $this->tab($this->nc2, 'dashboard.des')->assertInertia(fn (Assert $page) => $page
            ->where('reference', 'des')
            ->where('resultados.team.network', true)
            ->where('resultados.team.members_noun', 'diretores de equipa')
            ->where('resultados.team.scope_ids', $expected['des']['members'])
            ->where('resultados.policies.aprovadas', $expected['des']['aprovadas_month'])
            ->where('resultados.production.insurance.yearly.' . $month, $this->money($expected['des']['api_month']))
            ->where('resultados.fundings.efetuadas', 0)
        );

        // The DDJ reports to nc1 and not to nc2 — nc2 still sees him.
        $this->tab($this->nc2, 'dashboard.ddjs')->assertInertia(fn (Assert $page) => $page
            ->where('reference', 'ddjs')
            ->where('resultados.team.network', true)
            ->where('resultados.team.scope_ids', $expected['ddjs']['members'])
            ->where('resultados.policies.aprovadas', $expected['ddjs']['aprovadas_month'])
            ->where('resultados.production.insurance.yearly.' . $month, $this->money($expected['ddjs']['api_month']))
            ->where('resultados.fundings.efetuadas', 1)
            ->where('resultados.production.funding.yearly.' . $month, $this->money($expected['ddjs']['deed_month']))
        );
    }

    public function test_the_network_totals_are_the_company_wide_sums_of_the_personal_dashboards(): void
    {
        $this->seedNetwork();

        // Every consultant's own Pessoal, summed, must equal the C's tab —
        // the definition the reference table promises.
        $sum = ['aprovadas' => 0, 'canceladas' => 0, 'efetuadas' => 0, 'escriturados' => 0, 'pendentes' => 0];
        foreach ([$this->c1, $this->c2, $this->c3] as $consultant) {
            $r = $this->props($this->tab($consultant, 'dashboard'))['resultados'];
            $sum['aprovadas'] += $r['policies']['aprovadas'];
            $sum['canceladas'] += $r['policies']['canceladas'];
            $sum['efetuadas'] += $r['fundings']['efetuadas'];
            $sum['escriturados'] += $r['proposals_funding']['escriturados'];
            $sum['pendentes'] += $r['proposals_funding']['pendentes'];
        }

        $network = $this->props($this->tab($this->nc1, 'dashboard.cs'))['resultados'];

        $this->assertSame($sum['aprovadas'], $network['policies']['aprovadas']);
        $this->assertSame($sum['canceladas'], $network['policies']['canceladas']);
        $this->assertSame($sum['efetuadas'], $network['fundings']['efetuadas']);
        $this->assertSame($sum['escriturados'], $network['proposals_funding']['escriturados']);
        $this->assertSame($sum['pendentes'], $network['proposals_funding']['pendentes']);
    }

    public function test_picking_someone_narrows_to_them_and_an_outsider_falls_back_to_everyone(): void
    {
        $this->seedNetwork();

        $this->tab($this->nc1, 'dashboard.cs', ['team_member' => $this->c2->id])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.selected', $this->c2->id)
                ->where('resultados.team.scope_ids', [$this->c2->id])
                ->where('resultados.policies.aprovadas', 1)
                ->where('resultados.policies.canceladas', 1)
                ->where('resultados.fundings.efetuadas', 1)
            );

        // The other coordinator is not a consultant: not on the rail, so the
        // parameter cannot be used to read them through this tab.
        $this->tab($this->nc1, 'dashboard.cs', ['team_member' => $this->nc2->id])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.team.selected', null)
                ->where('resultados.policies.aprovadas', 3)
            );
    }

    // -------------------------------------------------------------------
    // Untouched neighbours
    // -------------------------------------------------------------------

    /**
     * LF-100341 (reunião de 25/09): o Coordenador deixou de ver só o próprio
     * ramo — lê a rede toda, como o Coordenador Nacional. Com o c2 no ramo
     * dele, o separador traz também o c1 e o c3, que pendem de outros.
     */
    public function test_a_regional_coordinator_now_reads_the_whole_network(): void
    {
        $this->seedNetwork();

        $regional = $this->user('Coordenador Regional', 'Coordinator');
        $this->c2->forceFill(['supervisor_id' => $regional->id])->save();

        $this->tab($regional, 'dashboard.cs')->assertInertia(fn (Assert $page) => $page
            ->where('role', 'Coordinator')
            ->where('resultados.team.network', true)
            ->where('resultados.team.scope_ids', $this->sameIds([$this->c1->id, $this->c2->id, $this->c3->id]))
            // c1 100 + 200 e c2 300 deste mês (o c3 só tem a do ano passado).
            ->where('resultados.policies.aprovadas', 3)
        );
    }

    public function test_the_team_tabs_stay_closed_to_roles_without_them(): void
    {
        $this->seedNetwork();

        $this->tab($this->c1, 'dashboard.cs')->assertRedirect(route('dashboard'));
        $this->tab($this->de, 'dashboard.des')->assertRedirect(route('dashboard'));
    }

    // -------------------------------------------------------------------
    // "Mais >>" — the lists a network counter opens
    // -------------------------------------------------------------------

    /**
     * LF-1503 (André 22/10) — «Rever Propostas» is open to the Coordenador
     * Nacional again, over the whole network: the "Mais >>" of the C's tab
     * opens the list with the network ids. Restored from before 3d690f25c,
     * which had closed the page to the role (LF-100322).
     */
    public function test_the_insurance_lists_open_for_the_national_coordinator_with_the_network_ids(): void
    {
        $this->seedNetwork();
        $ids = implode(',', [$this->c1->id, $this->c2->id, $this->c3->id]);

        // Used to abort(404) for the role — every "Mais >>" of the C's tab was dead.
        $this->tab($this->nc1, 'proposal.review', ['view' => 'policies', 'user_ids' => $ids])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('teamFilter.label', '3 consultores'));

        $policy = Policy::where('user_id', $this->c2->id)->whereNull('cancel_date')->first();
        $this->tab($this->nc1, 'proposal.review-policy', ['id' => $policy->id])->assertOk();
    }

    /**
     * The link says "every consultant", not 377 ids.
     *
     * The enumerated form was 4 478 characters on a staging with a handful of
     * people — 55% of nginx's default 8 KB request line — and breaks outright
     * above ~700 consultants. The marker must resolve to exactly the same set,
     * and must be inert for anyone whose dashboard does not read the network.
     */
    public function test_the_network_marker_resolves_to_the_same_people_as_the_ids(): void
    {
        $this->seedNetwork();
        $ids = implode(',', [$this->c1->id, $this->c2->id, $this->c3->id]);

        $byIds = $this->props($this->tab($this->nc1, 'proposal.review', ['view' => 'policies', 'user_ids' => $ids]));
        $byMarker = $this->props($this->tab($this->nc1, 'proposal.review', [
            'view' => 'policies', 'scope' => 'network', 'network_role' => 'Consultant',
        ]));

        $this->assertSame($byIds['policies'], $byMarker['policies']);
        $this->assertSame('3 consultores', $byMarker['teamFilter']['label']);

        // Another role's marker resolves to that role's people, not to this one's.
        $this->assertSame(
            '1 diretor de equipa',
            $this->props($this->tab($this->nc1, 'proposal.review', [
                'view' => 'policies', 'scope' => 'network', 'network_role' => 'TeamDirector',
            ]))['teamFilter']['label']
        );

        // A marker is not a permission: for a consultant it narrows nothing and
        // the page's own scope (their own rows) still applies.
        $consultantProps = $this->props($this->tab($this->c2, 'proposal.review', [
            'view' => 'policies', 'scope' => 'network', 'network_role' => 'Consultant',
        ]));
        $this->assertNull($consultantProps['teamFilter']);
        $this->assertSame(
            [$this->c2->id],
            collect($consultantProps['policies'])->pluck('user_id')->unique()->values()->all()
        );

        // Nonsense in the parameter changes nothing either.
        $this->assertNull($this->props($this->tab($this->nc1, 'proposal.review', [
            'view' => 'policies', 'scope' => 'network', 'network_role' => 'CEO',
        ]))['teamFilter']);

        // ...and neither does a shape the parameter was never meant to have.
        // `?network_role[]=x` used to reach a (string) cast and 500 the page
        // for any logged-in user — failing closed, but failing loudly, in our
        // error tracker rather than theirs.
        $arrayed = $this->actingAs($this->nc1)->get(
            route('proposal.review', ['view' => 'policies', 'scope' => 'network']) . '&network_role[]=Consultant'
        );
        $arrayed->assertOk();
        $this->assertNull($this->props($arrayed)['teamFilter']);
    }

    // -------------------------------------------------------------------
    // Privacy: the network is readable, the clients are not
    // -------------------------------------------------------------------

    /**
     * Asserted on the PAYLOAD, not on the rendered screen.
     *
     * The policy page never printed the holder's name (it reads a `policy.nif`
     * that does not exist), but `policies[]` ships whole Policy models — and
     * Policy is `$guarded = []` with no `$hidden`, so holder_name and
     * taxpayer_number travelled in the props of every policy in the network.
     * Searching the serialised props is the only assertion that catches that.
     */
    public function test_the_coordinator_payloads_carry_no_client_name_or_nif(): void
    {
        $this->seedNetwork();
        $ids = implode(',', [$this->c1->id, $this->c2->id, $this->c3->id]);

        // A policy linked to a real proposal, which is what makes the list
        // write `client_name` onto the row: that flattened copy of the holder's
        // name is how the first version of this fix leaked (52 of 825 rows on a
        // staging). Without the link the field is null and the sweep has
        // nothing to catch.
        $proposal = $this->insuranceProposalWithClient($this->c2);
        $policy = Policy::where('user_id', $this->c2->id)->whereNull('cancel_date')->firstOrFail();
        $policy->forceFill(['proposal_id' => $proposal->id])->save();

        // LF-1503 — the Coordenador Nacional opens the lists again (whole
        // network); a regional Coordinator over c2 stays as the second
        // coordinator, the anonymisation is the same for both.
        $regional = $this->regionalCoordinatorOverC2();

        $responses = [
            'lista de apólices' => $this->tab($this->nc1, 'proposal.review', ['view' => 'policies', 'user_ids' => $ids]),
            'lista de propostas' => $this->tab($this->nc1, 'proposal.review', ['user_ids' => $ids]),
            'lista de apólices (Coordenador)' => $this->tab($regional, 'proposal.review', ['view' => 'policies', 'user_ids' => $ids]),
            'lista de propostas (Coordenador)' => $this->tab($regional, 'proposal.review', ['user_ids' => $ids]),
            'detalhe da apólice' => $this->tab($this->nc1, 'proposal.review-policy', ['id' => $policy->id]),
        ];

        foreach ($responses as $where => $response) {
            $response->assertOk();
            $this->assertNoClientIdentity($this->props($response), $where);
        }

        // The page is told, so it can say the names are withheld instead of
        // rendering blanks.
        // The row that HAS a client is labelled; the rows that never had one
        // (policies imported without a proposal — most of the fixture) say
        // nothing, because "hidden" and "does not exist" must not read alike.
        $policyRows = collect($this->props($responses['lista de apólices'])['policies']);

        $this->assertSame(
            1,
            $policyRows->where('client_name', 'Cliente (Anónimo)')->count(),
            'só a apólice com proposta (e portanto com tomador) devia trazer o rótulo'
        );
        $this->assertGreaterThan(
            0,
            $policyRows->whereNull('client_name')->count(),
            'as apólices sem proposta não têm cliente para esconder'
        );

        $responses['lista de apólices']->assertInertia(fn (Assert $page) => $page
            ->where('isCoordinator', true)
        );
        $responses['detalhe da apólice']->assertInertia(fn (Assert $page) => $page
            ->where('isCoordinator', true)
            ->where('policy.holder_name', null)
            ->where('policy.taxpayer_number', null)
            // Still the policy: what it IS, just not who it belongs to.
            ->where('policy.id', $policy->id)
            // ...and still the CONSULTANT. `email` is only a client's inside a
            // client record: blanked everywhere it emptied the "Consultor"
            // card on this very screen.
            ->where('policy.user.email', $this->c2->email)
            ->where('policy.user.name', $this->c2->name)
        );
    }

    /**
     * The proposal detail: the worst of it. The page showed "Cliente
     * (Anónimo)" while the props carried the holder's citizen card, birth
     * date, address, phone, email and HEALTH ISSUES, plus every insured
     * person's name and NIF, and a policy with the NIF on it.
     */
    public function test_the_proposal_detail_carries_no_client_record_for_a_coordinator(): void
    {
        $this->seedNetwork();
        $proposal = $this->insuranceProposalWithClient($this->c2);

        $response = $this->tab($this->nc1, 'proposal.review-insurance-specific', ['id' => $proposal->id]);
        $response->assertOk();

        $this->assertNoClientIdentity($this->props($response), 'detalhe da proposta');

        $response->assertInertia(fn (Assert $page) => $page
            ->where('isCoordinator', true)
            ->where('proposal.proposal_details.policy_holder.name', null)
            // The client's address goes; the consultant's (asserted on the
            // policy detail) stays. Same key, different container.
            ->where('proposal.proposal_details.policy_holder.email', null)
            ->where('proposal.proposal_details.policy_holder.health_issues', null)
            ->where('proposal.proposal_details.policy_holder.citizen_card', null)
            // What the page prints in place of the name — and ONLY because the
            // name beside it is null. The label never covers for the strip:
            // take `name` out of CLIENT_SCOPED_KEYS and the label disappears
            // instead of sitting on top of a populated payload (asserted in
            // test_the_label_never_covers_for_a_failed_strip).
            ->where('proposal.proposal_details.policy_holder.anonymized_name', 'Cliente (Anónimo)')
            // LOOKUP_KEYS: a reference table hanging off a client record is not
            // the client. "Feminino" and "Cônjuge" are rows of a table shared
            // by everybody and say nothing about who the person is; blanking
            // them only left empty fields on screen. Both halves asserted —
            // the lookup survives, the client's own fields do not.
            ->where('proposal.proposal_details.insured_people.0.gender.name', 'Feminino')
            ->where('proposal.proposal_details.insured_people.0.family_relationship.name', 'Cônjuge')
            ->where('proposal.proposal_details.insured_people.0.name', null)
            ->where('proposal.proposal_details.insured_people.0.taxpayer_number', null)
            // Still the proposal: its state is exactly what the coordinator is here for.
            ->where('proposal.id', $proposal->id)
            ->etc()
        );
    }

    /**
     * The live control: the same sweep over the same pages, for the person who
     * sold the policy, must FIND the client. Without it, a strip that emptied
     * the lists altogether would pass every assertion above.
     */
    public function test_a_consultant_still_gets_their_own_clients_names(): void
    {
        $this->seedNetwork();
        $proposal = $this->insuranceProposalWithClient($this->c2);

        $list = json_encode($this->props($this->tab($this->c2, 'proposal.review', ['view' => 'policies'])), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString(self::CLIENT_NAME, $list, 'a lista do consultor perdeu o nome do cliente');

        $detail = json_encode(
            $this->props($this->tab($this->c2, 'proposal.review-insurance-specific', ['id' => $proposal->id])),
            JSON_UNESCAPED_UNICODE
        );
        $this->assertStringContainsString(self::CLIENT_NAME, $detail, 'o detalhe do consultor perdeu o tomador');
        $this->assertStringContainsString(self::CLIENT_HEALTH, $detail, 'o detalhe do consultor perdeu a informação de saúde');
        $this->assertStringContainsString(self::INSURED_NAME, $detail, 'o detalhe do consultor perdeu a pessoa segura');
    }

    /**
     * Pins the assumption that makes the `scope=network` roots fallback inert.
     *
     * `reviewProposals` passes the resolved ids as BOTH the people and the
     * roots when the marker resolved the set, which says what is true there:
     * nobody's team was folded in. Today that changes nothing —
     * `TeamFilterLabel::for()` converges, because `$roots ?: $userIds` and an
     * `$includesTeams` that is false either way give the same label and the
     * same note — so no assertion through the page can tell the fallback from
     * its absence, and a test written against the page would pass with the
     * line deleted.
     *
     * So the guard is put where the assumption lives instead. The day someone
     * teaches that service to distinguish "roots given" from "no roots" — a
     * plausible change: the note could reasonably say something different when
     * it knows the roots — this goes red, and that is the notice that the
     * fallback has become load-bearing and needs coverage of its own.
     */
    public function test_the_network_roots_fallback_is_inert_while_the_label_service_converges(): void
    {
        $this->seedNetwork();

        $ids = [$this->c1->id, $this->c2->id, $this->c3->id];

        $withRoots = \App\Services\TeamFilterLabel::for($ids, $ids);
        $withoutRoots = \App\Services\TeamFilterLabel::for($ids, null);

        $this->assertSame(
            $withRoots,
            $withoutRoots,
            'TeamFilterLabel deixou de convergir: o fallback de scope=network em '
            . 'ProposalsController::reviewProposals passou a ter efeito e precisa de teste próprio'
        );

        // And it is the label the network tabs actually show.
        $this->assertSame('3 consultores', $withRoots['label']);
    }

    /**
     * The label is a label, not a cover.
     *
     * Both relabels — the list's `client_name` and the detail's
     * `anonymized_name` — only ever name a field the strip already emptied. An
     * unconditional label is worse than none: it makes the SCREEN say "Cliente
     * (Anónimo)" over a payload that still holds the real name, which is how a
     * leak survives a browser pass. This pins the property directly, without
     * having to mutate the scrubber: a holder whose name the strip did not
     * remove gets no label.
     */
    public function test_the_label_never_covers_for_a_failed_strip(): void
    {
        $this->seedNetwork();
        $proposal = $this->insuranceProposalWithClient($this->c2);

        // The strip works, so the label is there.
        $this->tab($this->nc1, 'proposal.review-insurance-specific', ['id' => $proposal->id])
            ->assertInertia(fn (Assert $page) => $page
                ->where('proposal.proposal_details.policy_holder.name', null)
                ->where('proposal.proposal_details.policy_holder.anonymized_name', 'Cliente (Anónimo)')
                ->etc()
            );

        // Now the same page for someone who is NOT anonymised: the name is
        // there, so there is nothing to label — and nothing claiming there is.
        $this->tab($this->c2, 'proposal.review-insurance-specific', ['id' => $proposal->id])
            ->assertInertia(fn (Assert $page) => $page
                ->where('proposal.proposal_details.policy_holder.name', self::CLIENT_NAME)
                // Not merely null: the key is never written for a viewer who
                // is not anonymised.
                ->missing('proposal.proposal_details.policy_holder.anonymized_name')
                ->etc()
            );

        // Same property on the list: a row still carrying a name is not
        // labelled over.
        $policy = Policy::where('user_id', $this->c2->id)->whereNull('cancel_date')->firstOrFail();
        $policy->forceFill(['proposal_id' => $proposal->id])->save();

        $rows = collect($this->props($this->tab($this->c2, 'proposal.review', ['view' => 'policies']))['policies']);
        $this->assertNotContains(
            'Cliente (Anónimo)',
            $rows->pluck('client_name')->all(),
            'a lista do consultor não pode mostrar o rótulo de anonimato'
        );
    }

    /**
     * The search box must not answer a question the rows refuse to.
     *
     * Every row a coordinator sees reads "Cliente (Anónimo)", but the query
     * still filtered on the holder's real name — so typing a name and reading
     * the result count told you whether that person is a client of the company
     * and which row is theirs, letter by letter, without the name ever being
     * displayed. Same mistake as the payload, one layer down: the guard was on
     * the output, not on the question.
     */
    public function test_the_search_box_is_not_an_oracle_for_client_names(): void
    {
        $this->seedNetwork();
        $proposal = $this->insuranceProposalWithClient($this->c2);
        $policy = Policy::where('user_id', $this->c2->id)->whereNull('cancel_date')->firstOrFail();
        $policy->forceFill(['proposal_id' => $proposal->id])->save();

        // LF-1503 — the Coordenador Nacional opens the list again; the
        // regional Coordinator over c2 is checked alongside.
        $regional = $this->regionalCoordinatorOverC2();
        $rows = fn (string $viewer, array $query) => $this->props(
            $this->tab(match ($viewer) { 'nc' => $this->nc1, 'regional' => $regional, default => $this->c2 }, 'proposal.review', $query)
        );

        // The exact name, and a prefix of it — an oracle is built from prefixes.
        foreach ([self::CLIENT_NAME, 'Tomador Conf', 'Tomador'] as $needle) {
            foreach ([['view' => 'policies'], []] as $view) foreach (['nc', 'regional'] as $viewer) {
                $props = $rows($viewer, $view + ['search' => $needle]);

                $this->assertSame([], $props['policies'], "apólices: «{$needle}» devolveu linhas ao coordenador");
                $this->assertSame([], $props['proposals'], "propostas: «{$needle}» devolveu linhas ao coordenador");
            }
        }

        // Live control: the same search, for the consultant whose client it is.
        $own = $rows('c2', ['view' => 'policies', 'search' => self::CLIENT_NAME]);
        $this->assertNotEmpty($own['policies'], 'o consultor deixou de encontrar o seu próprio cliente');

        // And the box still works for the coordinator on what it should: the
        // policy number, the consultant and the status.
        $byNumber = $rows('nc', ['view' => 'policies', 'search' => $policy->number]);
        $this->assertNotEmpty($byNumber['policies'], 'o coordenador deixou de poder procurar por número de apólice');

        $byConsultant = $rows('nc', ['view' => 'policies', 'search' => 'Consultora Dois']);
        $this->assertNotEmpty($byConsultant['policies'], 'o coordenador deixou de poder procurar por consultor');
    }

    /**
     * LF-1374 — "só a leitura é alargada": the coordinator reads the network
     * and writes nothing. Reassignment was the one write the proposal page
     * still offered, and it came with a company-wide list of every eligible
     * user's id, name and email in the props.
     */
    public function test_a_coordinator_cannot_reassign_a_proposal(): void
    {
        $this->seedNetwork();

        $proposal = Proposal::factory()->insurance()->create(['creator_id' => $this->c1->id]);

        $this->assertFalse(\App\Services\ProcessAssignmentService::canReassign($this->nc1));

        // The route's own role middleware turns it away before the controller,
        // so the refusal is a redirect, not a 403. What makes it a refusal and
        // not a success is the proposal below — and the Diretor de Equipa in
        // the same request shape, who still gets it done.
        $this->actingAs($this->nc1)
            ->patch(route('proposals.update-assignment', ['id' => $proposal->id]), ['assigned_id' => $this->c2->id]);

        $this->assertNull($proposal->fresh()->assigned_id, 'o coordenador reatribuiu a proposta');

        // Live-vs-guarded discriminator: the same call by a role that may.
        $this->c2->forceFill(['supervisor_id' => $this->de->id])->save();
        // LF-100264: reatribuir é EDITAR — a proposta tem de ser da equipa do
        // DE (antes a PATCH aceitava qualquer proposta), por isso o autor
        // também passa para baixo dele.
        $this->c1->forceFill(['supervisor_id' => $this->de->id])->save();

        $this->actingAs($this->de)
            ->patch(route('proposals.update-assignment', ['id' => $proposal->id]), ['assigned_id' => $this->c2->id]);

        $this->assertSame($this->c2->id, $proposal->fresh()->assigned_id, 'o DE devia poder reatribuir');
    }

    /**
     * /painel/producao has no tab on any dashboard, but the URL is reachable
     * and it hands over a colleague's record. It read `=== 'Coordinator'`, so
     * the national one got the full name and the email where the regional one
     * gets a first name and nothing else.
     */
    public function test_the_production_page_anonymises_colleagues_for_a_coordinator(): void
    {
        $this->seedNetwork();

        // LF-100403: o id real no URL já não escolhe ninguém para a coordenação
        // (dava a produção daquela pessoa); fica a produção da empresa.
        $this->tab($this->nc1, 'dashboard.production', ['user_id' => $this->c2->id])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.is_anonymized', true)
                ->where('resultados.selected_user', null)
                ->where('resultados.selected_user_id', null)
            );

        // The discriminator: the CEO reads the same page and gets the person.
        $ceo = $this->user('CEO Teste', 'CEO');

        $this->tab($ceo, 'dashboard.production', ['user_id' => $this->c2->id])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.is_anonymized', false)
                ->where('resultados.selected_user.name', $this->c2->name)
                ->where('resultados.selected_user.email', $this->c2->email)
            );
    }

    // -------------------------------------------------------------------
    // The tabs stay disjoint
    // -------------------------------------------------------------------

    /**
     * "Com equipa" sweeps descendants of ANY role, so on a network tab it can
     * only ever pull in people of OTHER roles: every holder of the tab's own
     * role is already on the rail. On dev that is real — the single DDJ reports
     * to a consultant, so one click moved "todos os consultores da L&F" from
     * 907 active policies to 969 and the C's and DDJ's tabs overlapped.
     */
    public function test_com_equipa_cannot_widen_a_network_tab(): void
    {
        $this->seedNetwork();

        // The shape that caused it: a DDJ hanging below a consultant.
        $this->ddj->forceFill(['supervisor_id' => $this->c1->id])->save();

        $plain = $this->props($this->tab($this->nc1, 'dashboard.cs'))['resultados'];
        $swept = $this->props($this->tab($this->nc1, 'dashboard.cs', ['team_scope' => 'team']))['resultados'];

        $this->assertSame($plain['policies']['aprovadas'], $swept['policies']['aprovadas']);
        $this->assertSame($plain['team']['scope_ids'], $swept['team']['scope_ids']);
        // LF-100336 — as duas igualdades acima só provam que o parâmetro é
        // ignorado: se o separador de rede passasse a somar subárvores, plain
        // e swept alargavam JUNTOS e continuavam iguais. Âncora pelo conteúdo:
        // o C1 está no âmbito, o DDJ pendurado debaixo dele não.
        $this->assertContains($this->c1->id, $swept['team']['scope_ids']);
        $this->assertNotContains($this->ddj->id, $swept['team']['scope_ids']);
        // The toggle is not offered either, so nothing on screen promises it.
        $this->assertFalse($swept['team']['scope_available']);
        $this->assertSame('personal', $swept['team']['scope']);

        // LF-100305: o interruptor "Individual / Com equipa" saiu no #367 e os
        // separadores de estrutura ficam SEMPRE individuais. Um team_scope=team
        // antigo é ignorado: o C1 conta só por ele, e o DDJ pendurado debaixo
        // dele fica no separador dos DDJ's. LF-100341: o Coordenador lê agora a
        // rede (já não um ramo), e a regra continua a mesma.
        $regional = $this->user('Coordenador Regional', 'Coordinator');
        $this->c1->forceFill(['supervisor_id' => $regional->id])->save();

        foreach ([[], ['team_scope' => 'team']] as $query) {
            $branch = $this->props($this->tab($regional, 'dashboard.cs', $query))['resultados'];
            $this->assertSame('personal', $branch['team']['scope']);
            // Âncora positiva: exactamente os três C's da rede (o C1 incluído);
            // o DDJ pendurado debaixo do C1 não entra.
            $this->assertTrue(($this->sameIds([$this->c1->id, $this->c2->id, $this->c3->id]))($branch['team']['scope_ids']));
            $this->assertNotContains($this->ddj->id, $branch['team']['scope_ids']);
        }
    }

    /**
     * NETWORK_WIDE_ROLES is the coordinator roles (LF-100341:
     * ProductionScope::COORDINATOR_ROLES), and mutating it away stayed green
     * because TEAM_TAB_ROLES blocks everyone else from these tabs. The CEO does
     * reach them, so the CEO is the discriminator: they must still get their
     * subtree until LF-1378 decides otherwise.
     */
    public function test_only_the_coordinators_read_the_whole_network(): void
    {
        $this->seedNetwork();

        $ceo = $this->user('CEO Teste', 'CEO');
        $this->c1->forceFill(['supervisor_id' => $ceo->id])->save();

        $this->tab($ceo, 'dashboard.cs')->assertInertia(fn (Assert $page) => $page
            ->where('role', 'CEO')
            ->where('resultados.team.network', false)
            ->where('resultados.team.scope_ids', [$this->c1->id])
        );
    }
}
