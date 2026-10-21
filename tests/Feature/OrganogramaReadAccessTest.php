<?php

namespace Tests\Feature;

use App\Http\Controllers\OrganogramaController;
use App\Http\Middleware\StaffManagementAccess;
use App\Models\BusinessSector;
use App\Models\User;
use App\Services\Mida\MidaSystemPrompt;
use App\Support\OrganogramaAccess;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100195 — só os papéis que gerem a equipa leem o organograma (decisão do
 * André, 20/10/2026). Antes, qualquer utilizador autenticado abria
 * /organograma; o Consultor e o Formando recebiam o superior e eles próprios,
 * e quem estava fora da definição de âmbito (Coordenador, Marketing, Academia,
 * Crédito, Imobiliário…) recebia a rede inteira e a lista «sem supervisor».
 *
 * A lista é OrganogramaAccess::ROLES (ver lá porque é a interseção do cartão
 * com a gestão da equipa). Três pontas leem-na e têm de concordar papel a
 * papel: o OrganogramaController (404), o cartão (routeAccess.organograma) e o
 * mapa da Mida.
 */
class OrganogramaReadAccessTest extends TestCase
{
    use RefreshDatabase;

    private const ALLOWED = 'abre';

    private const NOT_FOUND = 404;

    /**
     * Cada papel do RolesSeeder → o que /organograma lhe responde. Lista
     * fechada: um papel novo no seeder faz o teste parar até ser decidido aqui.
     */
    private const EXPECTED = [
        'CEO' => self::ALLOWED,
        'OperationsDirector' => self::ALLOWED,
        'NationalCoordinator' => self::ALLOWED,
        'TeamDirector' => self::ALLOWED,
        'JuniorDistrictDirector' => self::ALLOWED,
        // Tinham o cartão mas não gerem a equipa (/equipa recusa-os).
        'SuperAdmin' => self::NOT_FOUND,
        'Coordinator' => self::NOT_FOUND,
        'NorthCoordinator' => self::NOT_FOUND,
        'SouthCoordinator' => self::NOT_FOUND,
        'MarketingDirector' => self::NOT_FOUND,
        // Gerem a equipa mas nunca tiveram o cartão.
        'AdministrativeCoordinator' => self::NOT_FOUND,
        'FinancialDirector' => self::NOT_FOUND,
        'CreditTeamManager' => self::NOT_FOUND,
        // Nem cartão nem equipa.
        'Consultant' => self::NOT_FOUND,
        'Trainee' => self::NOT_FOUND,
        'AcademyDirector' => self::NOT_FOUND,
        'Trainer' => self::NOT_FOUND,
        'CreditManager' => self::NOT_FOUND,
        'RealEstateManager' => self::NOT_FOUND,
        'RealEstateAgent' => self::NOT_FOUND,
        // RestrictVisualDesigner recusa-o antes de qualquer guarda da rota.
        '3D Designer' => 403,
        // EnsureUserIsActive termina a sessão em qualquer rota.
        'Inactive' => 'login',
    ];

    /**
     * Onde o cartão é desenhado para cada papel que o tem: o papel tem de
     * receber de facto a entrada, não só a permissão.
     */
    private const CARD_DRAWN_IN = [
        'CEO' => 'Components/Homepage/Responsibilities/TopLevel/CommercialResponsibilities.jsx',
        'OperationsDirector' => 'Components/Homepage/Responsibilities/TopLevel/CommercialResponsibilities.jsx',
        'NationalCoordinator' => 'Components/Homepage/Responsibilities/TopLevel/CommercialResponsibilities.jsx',
        'TeamDirector' => 'Components/Homepage/Responsibilities/TeamDirectorResponsibilities.jsx',
        'JuniorDistrictDirector' => 'Components/Homepage/Responsibilities/JuniorDistrictDirectorResponsibilities.jsx',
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
        $response = $this->visit($this->userWithRole($role));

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
        $allowed = array_keys(array_filter(self::EXPECTED, fn ($e) => $e === self::ALLOWED));

        $this->assertEqualsCanonicalizing($allowed, OrganogramaAccess::ROLES);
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

    /** Quem lê gere a equipa, e tem mesmo o cartão desenhado na sua página. */
    public function test_every_reader_manages_staff_and_has_the_card_on_its_homepage(): void
    {
        $this->assertEqualsCanonicalizing(OrganogramaAccess::ROLES, array_keys(self::CARD_DRAWN_IN));

        foreach (OrganogramaAccess::ROLES as $role) {
            $this->assertContains($role, StaffManagementAccess::ROLES, "{$role} lê o organograma sem gerir a equipa");

            $source = file_get_contents(resource_path('js/'.self::CARD_DRAWN_IN[$role]));
            $this->assertStringContainsString('<OrganizationalChartCard', $source, "{$role}: o cartão saiu de ".self::CARD_DRAWN_IN[$role]);
        }

        // O cartão segue routeAccess.organograma, e não uma lista própria.
        $card = file_get_contents(resource_path('js/Components/Homepage/ResponsibilityCards/OrganizationalChart.jsx'));
        $this->assertStringContainsString('useRouteAccess("organograma")', $card);
    }

    public function test_a_second_role_that_reads_opens_it_and_one_that_does_not_never_closes_it(): void
    {
        // Âncora: o Consultor sozinho é recusado.
        $consultant = $this->userWithRole('Consultant');
        $this->visit($consultant)->assertNotFound();

        $consultant->assignRole('TeamDirector');
        $this->visit(User::find($consultant->id))->assertOk();
    }

    /**
     * A escrita (updateSupervisor) já tem a lista própria (EDIT_ROLES, que o
     * `role:` da rota espelha). Fica fixada aqui a diferença para a leitura,
     * para que mudar uma das duas obrigue a olhar para a outra: a Coordenadora
     * Administrativa e a Diretora Financeira podem mudar um superior mas não
     * abrem o organograma; o DE e o DDJ leem a sua estrutura e não a mudam.
     */
    public function test_the_write_list_differs_from_the_read_list_only_where_recorded(): void
    {
        $edit = (new \ReflectionClassConstant(OrganogramaController::class, 'EDIT_ROLES'))->getValue();

        $this->assertEqualsCanonicalizing(['AdministrativeCoordinator', 'FinancialDirector'], array_values(array_diff($edit, OrganogramaAccess::ROLES)));
        $this->assertEqualsCanonicalizing(['TeamDirector', 'JuniorDistrictDirector'], array_values(array_diff(OrganogramaAccess::ROLES, $edit)));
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
}
