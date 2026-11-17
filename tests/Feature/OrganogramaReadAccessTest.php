<?php

namespace Tests\Feature;

use App\Http\Controllers\OrganogramaController;
use App\Models\BusinessSector;
use App\Models\User;
use App\Services\Mida\MidaSystemPrompt;
use App\Support\OrganogramaAccess;
use App\Support\VisibilityScope;
use App\Models\GeneralSetting;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100195 — a leitura do organograma deixou de estar aberta a qualquer
 * utilizador autenticado (André, 20/10 e 21/10). Lê quem gere a equipa
 * (OrganogramaAccess::STAFF_ROLES) e quem a definição «âmbito de visibilidade
 * por cargo» governa (VisibilityScope::ROLES), com o âmbito que ela lhe dá.
 * Recusados: a Academia, o Crédito e o Imobiliário.
 *
 * Quatro pontas leem OrganogramaAccess e têm de concordar papel a papel: o
 * OrganogramaController (404), o cartão (routeAccess.organograma), o mapa da
 * Mida e o artigo do manual (ManualOrganogramaRolesTest).
 */
class OrganogramaReadAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALLOWED = 'abre';

    private const NOT_FOUND = 404;

    /** LF-100694 — sem equipa 404; com alguém ativo abaixo abre. */
    private const WITH_TEAM = 'abre só com equipa';

    /**
     * Cada papel do RolesSeeder → o que /organograma lhe responde. Lista
     * fechada: um papel novo no seeder faz o teste parar até ser decidido aqui.
     */
    private const EXPECTED = [
        // Gerem a equipa (André, 21/10).
        'CEO' => self::ALLOWED,
        'SuperAdmin' => self::ALLOWED,
        'OperationsDirector' => self::ALLOWED,
        'NationalCoordinator' => self::ALLOWED,
        'Coordinator' => self::ALLOWED,
        'NorthCoordinator' => self::ALLOWED,
        'SouthCoordinator' => self::ALLOWED,
        'AdministrativeCoordinator' => self::ALLOWED,
        'FinancialDirector' => self::ALLOWED,
        'MarketingDirector' => self::ALLOWED,
        'TeamDirector' => self::ALLOWED,
        'JuniorDistrictDirector' => self::ALLOWED,
        // Governados pela definição de âmbito, mas sem equipa a página só
        // mostrava o superior e o próprio (LF-100694, André 09/11).
        'Consultant' => self::WITH_TEAM,
        'Trainee' => self::WITH_TEAM,
        // Nem gerem a equipa nem estão na definição.
        'AcademyDirector' => self::NOT_FOUND,
        'Trainer' => self::NOT_FOUND,
        'CreditManager' => self::NOT_FOUND,
        'CreditTeamManager' => self::NOT_FOUND,
        'RealEstateManager' => self::NOT_FOUND,
        'RealEstateAgent' => self::NOT_FOUND,
        // RestrictVisualDesigner recusa-o antes de qualquer guarda da rota.
        '3D Designer' => 403,
        // EnsureUserIsActive termina a sessão em qualquer rota.
        'Inactive' => 'login',
    ];

    private const COMMERCIAL = 'Components/Homepage/Responsibilities/TopLevel/CommercialResponsibilities.jsx';

    /**
     * Onde o cartão é desenhado para cada papel que lê: o papel tem de receber
     * de facto a entrada, não só a permissão (oferta = rota).
     */
    private const CARD_DRAWN_IN = [
        // Página do CEO / Coordenador / Diretor de Operações → «Área Comercial».
        'CEO' => self::COMMERCIAL,
        'SuperAdmin' => self::COMMERCIAL,
        'OperationsDirector' => self::COMMERCIAL,
        'NationalCoordinator' => self::COMMERCIAL,
        'Coordinator' => self::COMMERCIAL,
        'NorthCoordinator' => 'Components/Homepage/Responsibilities/RegionalCoordinatorResponsibilities.jsx',
        'SouthCoordinator' => 'Components/Homepage/Responsibilities/RegionalCoordinatorResponsibilities.jsx',
        'AdministrativeCoordinator' => 'Components/Homepage/Responsibilities/AdministrativeCoordinatorResponsibilities.jsx',
        'FinancialDirector' => 'Components/Homepage/Responsibilities/FinancialDirectorResponsibilities.jsx',
        'MarketingDirector' => 'Components/Homepage/Responsibilities/MarketingDirectorResponsibilities.jsx',
        'TeamDirector' => 'Components/Homepage/Responsibilities/TeamDirectorResponsibilities.jsx',
        'JuniorDistrictDirector' => 'Components/Homepage/Responsibilities/JuniorDistrictDirectorResponsibilities.jsx',
        'Consultant' => 'Components/Homepage/Responsibilities/ConsultantResponsibilities.jsx',
        'Trainee' => 'Components/Homepage/Responsibilities/TraineeResponsibilities.jsx',
    ];

    private User $unlinked;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        // Alguém sem supervisor nem subordinados: vai para a lista «sem supervisor».
        $this->unlinked = $this->userWithRole('Consultant');
        $this->unlinked->forceFill(['name' => 'Pessoa Sem Supervisor LF100195'])->save();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'can_access_insurance' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function subordinateOf(User $supervisor, string $role = 'Trainee'): User
    {
        $child = $this->userWithRole($role);
        $child->forceFill(['supervisor_id' => $supervisor->id])->save();

        return $child;
    }

    private function visit(User $user): TestResponse
    {
        return $this->actingAs($user)->get(route('organograma.index'));
    }

    /** @return array<string, array{string, string|int}> */
    public static function seededRoles(): array
    {
        $cases = [];
        foreach (self::EXPECTED as $role => $expected) {
            $cases[$role] = [$role, $expected];
        }

        return $cases;
    }

    public function test_the_role_table_covers_exactly_the_seeded_roles(): void
    {
        $seeded = Role::pluck('name')->sort()->values()->all();
        $listed = collect(array_keys(self::EXPECTED))->sort()->values()->all();

        $this->assertSame($seeded, $listed, 'um papel do RolesSeeder sem decisão (ou uma decisão sem papel) em EXPECTED');
    }

    /** @dataProvider seededRoles */
    public function test_each_seeded_role_reads_the_organogram_or_is_refused(string $role, string|int $expected): void
    {
        $user = $this->userWithRole($role);
        $response = $this->visit($user);

        if ($expected === self::WITH_TEAM) {
            $response->assertNotFound();
            $this->assertStringNotContainsString($this->unlinked->name, (string) $response->getContent());

            $this->subordinateOf($user);
            $this->visit($user)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Organograma/Index')
                ->has('tree'));

            return;
        }

        if ($expected === self::ALLOWED) {
            $response->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Organograma/Index')
                ->has('tree'));

            return;
        }

        if ($expected === 'login') {
            $response->assertRedirect(route('login'));
        } else {
            $response->assertStatus($expected);
        }
        // Recusado não é uma página vazia: nem o componente nem a lista.
        $this->assertStringNotContainsString('Organograma/Index', (string) $response->getContent());
        $this->assertStringNotContainsString($this->unlinked->name, (string) $response->getContent());
    }

    public function test_access_class_roles_are_exactly_the_allowed_rows(): void
    {
        $allowed = array_keys(array_filter(self::EXPECTED, fn ($e) => $e === self::ALLOWED || $e === self::WITH_TEAM));

        $this->assertEqualsCanonicalizing($allowed, OrganogramaAccess::roles());
        // A lista é a soma das duas partes, e a definição entra inteira: um
        // papel acrescentado a VisibilityScope::ROLES fica coberto sozinho.
        $this->assertEqualsCanonicalizing(
            array_values(array_unique([...OrganogramaAccess::STAFF_ROLES, ...array_keys(VisibilityScope::ROLES)])),
            OrganogramaAccess::roles(),
        );
        foreach (array_keys(VisibilityScope::ROLES) as $governed) {
            $user = $this->userWithRole($governed);
            if (in_array($governed, OrganogramaAccess::TEAM_ONLY_ROLES, true)) {
                $this->assertFalse(OrganogramaAccess::allows($user), "{$governed} sem equipa lê");
                $this->subordinateOf($user);
            }
            $this->assertTrue(OrganogramaAccess::allows($user), "{$governed} está na definição de âmbito e não lê");
        }
        $this->assertSame(
            array_keys(array_filter(self::EXPECTED, fn ($e) => $e === self::WITH_TEAM)),
            OrganogramaAccess::TEAM_ONLY_ROLES,
        );
    }

    /**
     * Âncora menu ↔ rota: para cada papel, o cartão (routeAccess.organograma na
     * página inicial) e o mapa da Mida oferecem /organograma exatamente quando
     * a rota abre.
     */
    public function test_card_mida_map_and_route_agree_for_every_seeded_role(): void
    {
        $offered = 0;
        $withheld = 0;
        $divergences = [];

        foreach (Role::pluck('name') as $role) {
            $user = $this->userWithRole($role);
            $opens = $this->visit($user)->isOk();

            // O Inativo não tem página inicial nem Mida: a sessão termina.
            if ($role === 'Inactive') {
                $this->assertFalse($opens);
                continue;
            }

            $card = null;
            $this->actingAs($user)->get(route('homepage'))
                ->assertOk()
                ->assertInertia(function (Assert $page) use (&$card) {
                    $card = $page->toArray()['props']['routeAccess']['organograma'] ?? null;
                });
            $this->assertIsBool($card, "{$role}: routeAccess sem a entrada organograma");

            $inMidaMap = str_contains(MidaSystemPrompt::platformMap($user), '/organograma');

            if ($card !== $opens) {
                $divergences[] = "{$role}: cartão ".($card ? 'desenhado' : 'escondido').', rota '.($opens ? 'abre' : 'recusa');
            }
            if ($inMidaMap !== $opens) {
                $divergences[] = "{$role}: mapa da Mida ".($inMidaMap ? 'lista' : 'não lista').' /organograma, rota '.($opens ? 'abre' : 'recusa');
            }
            $opens ? $offered++ : $withheld++;
        }

        $this->assertSame([], $divergences);
        $this->assertGreaterThan(0, $offered, 'nenhum papel abriu o organograma');
        $this->assertGreaterThan(0, $withheld, 'nenhum papel foi recusado');
    }

    /** Cada papel que lê tem o cartão desenhado na sua página. */
    public function test_every_reader_has_the_card_on_its_homepage(): void
    {
        $this->assertEqualsCanonicalizing(OrganogramaAccess::roles(), array_keys(self::CARD_DRAWN_IN));

        foreach (OrganogramaAccess::roles() as $role) {
            $source = file_get_contents(resource_path('js/'.self::CARD_DRAWN_IN[$role]));
            $this->assertStringContainsString('<OrganizationalChartCard', $source, "{$role}: o cartão saiu de ".self::CARD_DRAWN_IN[$role]);
        }

        // O cartão segue routeAccess.organograma, e não uma lista própria.
        $card = file_get_contents(resource_path('js/Components/Homepage/ResponsibilityCards/OrganizationalChart.jsx'));
        $this->assertStringContainsString('useRouteAccess("organograma")', $card);
    }

    public function test_a_second_role_that_reads_opens_it_and_one_that_does_not_never_closes_it(): void
    {
        // Âncora: a Super Gestora de Crédito sozinha é recusada.
        $user = $this->userWithRole('CreditManager');
        $this->visit($user)->assertNotFound();

        $user->assignRole('TeamDirector');
        $this->visit(User::find($user->id))->assertOk();
    }

    /**
     * A escrita (updateSupervisor) tem a lista própria (EDIT_ROLES, que o
     * `role:` da rota espelha). Quem escreve tem de ler: ninguém muda um
     * superior num ecrã que não abre.
     */
    public function test_everyone_who_can_change_a_supervisor_can_read_the_organogram(): void
    {
        $edit = (new \ReflectionClassConstant(OrganogramaController::class, 'EDIT_ROLES'))->getValue();

        $this->assertNotEmpty($edit);
        $this->assertSame([], array_values(array_diff($edit, OrganogramaAccess::roles())));
    }

    /**
     * Consultor e Formando com equipa e `propria_estrutura` (o valor por
     * omissão): o superior direto, eles próprios e a equipa, sem a lista «sem
     * supervisor».
     */
    public function test_consultant_and_trainee_read_their_own_structure_by_default(): void
    {
        $de = $this->userWithRole('TeamDirector');
        $peer = $this->userWithRole('Consultant');
        $peer->forceFill(['supervisor_id' => $de->id])->save();

        foreach (['Consultant', 'Trainee'] as $role) {
            $viewer = $this->userWithRole($role);
            $viewer->forceFill(['supervisor_id' => $de->id])->save();
            $this->subordinateOf($viewer);

            $this->visit($viewer)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('scope', VisibilityScope::OWN_STRUCTURE)
                ->where('unlinked', [])
                ->where('tree.0.id', $de->id)
                ->where('tree.0.children', fn ($children) => collect($children)->pluck('id')->all() === [$viewer->id]));
        }
    }

    /** @return array<string, array{string, string, string}> */
    public static function secondRoleCases(): array
    {
        return [
            // Um segundo papel que NÃO lê o organograma não alarga nada.
            'Consultor + Super Gestor de Crédito' => ['Consultant', 'CreditManager', VisibilityScope::OWN_STRUCTURE],
            'Super Gestor de Crédito + Consultor' => ['CreditManager', 'Consultant', VisibilityScope::OWN_STRUCTURE],
            'Formando + Formador' => ['Trainee', 'Trainer', VisibilityScope::OWN_STRUCTURE],
            // Um que lê com a rede inteira alarga (união de papéis).
            'Consultor + Coordenador' => ['Consultant', 'Coordinator', VisibilityScope::WHOLE_NETWORK],
        ];
    }

    /**
     * LF-100195 (revisão) — o âmbito só é alargado por papéis que leem o
     * organograma (OrganogramaAccess::roles() como $wideningRoles).
     *
     * @dataProvider secondRoleCases
     */
    public function test_only_a_second_role_that_reads_widens_the_scope(string $first, string $second, string $scope): void
    {
        $de = $this->userWithRole('TeamDirector');
        $viewer = $this->userWithRole($first);
        $viewer->assignRole($second);
        $viewer->forceFill(['supervisor_id' => $de->id])->save();
        // LF-100694 — o Consultor/Formando só lê com equipa.
        $this->subordinateOf($viewer);
        $other = $this->userWithRole('TeamDirector');

        $this->visit(User::find($viewer->id))->assertOk()->assertInertia(function (Assert $page) use ($scope, $other) {
            $props = $page->toArray()['props'];
            $this->assertSame($scope, $props['scope']);
            $ids = collect($props['tree'])->pluck('id')->merge(collect($props['unlinked'])->pluck('id'));
            if ($scope === VisibilityScope::OWN_STRUCTURE) {
                $this->assertSame([], $props['unlinked']);
                $this->assertNotContains($other->id, $ids->all());
            } else {
                $this->assertContains($this->unlinked->id, collect($props['unlinked'])->pluck('id')->all());
                $this->assertContains($other->id, $ids->all());
            }
        });
    }

    /** @return array<string, array{string, bool}> */
    public static function operationsDirectorSecondRoles(): array
    {
        return [
            // Não lê o organograma: não alarga, o DO fica na sua estrutura.
            'DO + Super Gestor de Crédito' => ['CreditManager', false],
            // Âncora: lê com a rede inteira, alarga.
            'DO + Coordenador Nacional' => ['NationalCoordinator', true],
        ];
    }

    /** Na escrita o Nacional reestrutura só a sua rede (LF-1506), por isso a âncora é outra. */
    public static function operationsDirectorSecondRolesForMove(): array
    {
        return [
            'DO + Super Gestor de Crédito' => ['CreditManager', false],
            // Âncora: lê com a rede inteira e não tem limite de rede, alarga.
            'DO + Coordenador Administrativo' => ['AdministrativeCoordinator', true],
            // LF-1506: o limite de rede do Nacional vale também com um segundo papel.
            'DO + Coordenador Nacional' => ['NationalCoordinator', false],
        ];
    }

    /**
     * LF-100195 (revisão) — a mesma regra na escrita: o controlo de âmbito do
     * updateSupervisor só deixa um segundo papel alargar se ele ler o
     * organograma.
     *
     * @dataProvider operationsDirectorSecondRolesForMove
     */
    public function test_update_supervisor_scope_is_widened_only_by_a_role_that_reads(string $second, bool $moves): void
    {
        $settings = VisibilityScope::settings();
        $settings['OperationsDirector'] = VisibilityScope::OWN_STRUCTURE;
        GeneralSetting::updateOrCreate(
            ['key' => VisibilityScope::SETTING_KEY],
            ['value' => json_encode($settings), 'type' => 'json']
        );

        $od = $this->userWithRole('OperationsDirector');
        $od->assignRole($second);
        $foreignDe = $this->userWithRole('TeamDirector');
        $foreignDdj = $this->userWithRole('JuniorDistrictDirector');

        $response = $this->actingAs(User::find($od->id))
            ->patch(route('organograma.update-supervisor', $foreignDe), ['supervisor_id' => $foreignDdj->id]);

        if ($moves) {
            $response->assertStatus(302);
            $this->assertSame($foreignDdj->id, (int) $foreignDe->fresh()->supervisor_id);
        } else {
            $response->assertForbidden();
            $this->assertNull($foreignDe->fresh()->supervisor_id);
        }
    }

    /** A definição manda: o Consultor em `rede_inteira` vê a rede toda. */
    public function test_switching_the_consultant_setting_to_whole_network_gives_the_whole_tree(): void
    {
        $de = $this->userWithRole('TeamDirector');
        $viewer = $this->userWithRole('Consultant');
        $viewer->forceFill(['supervisor_id' => $de->id])->save();
        $other = $this->userWithRole('TeamDirector');
        $otherChild = $this->userWithRole('Consultant');
        $otherChild->forceFill(['supervisor_id' => $other->id])->save();

        // Âncora: por omissão um Consultor sem equipa nem entra (LF-100694).
        $this->visit($viewer)->assertNotFound();

        $settings = VisibilityScope::settings();
        $settings['Consultant'] = VisibilityScope::WHOLE_NETWORK;
        GeneralSetting::updateOrCreate(
            ['key' => VisibilityScope::SETTING_KEY],
            ['value' => json_encode($settings), 'type' => 'json']
        );

        $this->visit($viewer)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('scope', VisibilityScope::WHOLE_NETWORK)
            ->where('tree', fn ($tree) => collect($tree)->pluck('id')->contains($other->id))
            ->where('unlinked', fn ($unlinked) => collect($unlinked)->pluck('id')->contains($this->unlinked->id)));
    }

    public function test_a_reader_with_the_whole_network_still_gets_the_unlinked_list(): void
    {
        // A guarda nova não pode esvaziar a página de quem lê: o CEO continua a
        // receber a lista «sem supervisor».
        $this->visit($this->userWithRole('CEO'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('scope', 'rede_inteira')
                ->where('unlinked', fn ($unlinked) => collect($unlinked)->pluck('id')->contains($this->unlinked->id)));
    }

    /**
     * LF-100694 — o pedido do cliente (05/11, ponto 7): quem não tem equipa
     * não vê o organograma. As quatro pontas (rota, cartão, mapa da Mida) e a
     * regra por pessoa: com alguém ativo abaixo abre, só com inativos não.
     */
    public function test_trainee_and_consultant_without_a_team_get_no_card_no_mida_link_and_no_page(): void
    {
        $de = $this->userWithRole('TeamDirector');

        foreach (OrganogramaAccess::TEAM_ONLY_ROLES as $role) {
            $viewer = $this->userWithRole($role);
            $viewer->forceFill(['supervisor_id' => $de->id])->save();

            $this->visit($viewer)->assertNotFound();
            $this->actingAs($viewer)->get(route('homepage'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('routeAccess.organograma', false));
            $this->assertStringNotContainsString('/organograma', MidaSystemPrompt::platformMap($viewer));

            // Só um subordinado inativo: continua sem equipa.
            $inactive = $this->subordinateOf($viewer, 'Inactive');
            $this->visit($viewer)->assertNotFound();

            // A pessoa ativa por baixo do inativo conta (o organograma desenha-a).
            $this->subordinateOf($inactive, 'Trainee');
            $this->visit($viewer)->assertOk();
            $this->actingAs($viewer)->get(route('homepage'))->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('routeAccess.organograma', true));
            $this->assertStringContainsString('/organograma', MidaSystemPrompt::platformMap($viewer));
        }
    }

    /** A definição continua a mandar: o Formando em `rede_inteira` lê sem equipa. */
    public function test_whole_network_setting_opens_it_without_a_team(): void
    {
        $viewer = $this->userWithRole('Trainee');
        $this->visit($viewer)->assertNotFound();

        $settings = VisibilityScope::settings();
        $settings['Trainee'] = VisibilityScope::WHOLE_NETWORK;
        GeneralSetting::updateOrCreate(
            ['key' => VisibilityScope::SETTING_KEY],
            ['value' => json_encode($settings), 'type' => 'json']
        );

        $this->visit($viewer)->assertOk();
    }

    /** Um segundo papel que lê sem condição abre, mesmo sem equipa. */
    public function test_a_teamless_consultant_who_is_also_a_team_director_opens_it(): void
    {
        $viewer = $this->userWithRole('Consultant');
        $this->visit($viewer)->assertNotFound();

        $viewer->assignRole('TeamDirector');
        $this->visit(User::find($viewer->id))->assertOk();
    }
}
