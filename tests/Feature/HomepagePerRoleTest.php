<?php

namespace Tests\Feature;

use App\Http\Controllers\HomepageController;
use App\Models\AcademyCandidate;
use App\Models\AcademyTrainee;
use App\Models\BusinessSector;
use App\Models\User;
use Database\Seeders\PolicyStatusSeeder;
use Database\Seeders\ProposalStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-100326 — a página inicial de TODOS os papéis do RolesSeeder.
 *
 * Antes: Inactive, NorthCoordinator, SouthCoordinator e RealEstateManager não
 * tinham resources/js/Pages/Homepage/<Papel>.jsx e a página inicial dava 500
 * (Vite manifest). Este teste percorre os papéis do seeder contra um mapa
 * FECHADO papel → página: um papel novo no seeder sem entrada aqui faz parar o
 * teste, e um papel que perca a sua página cai na página por omissão — que não
 * é a esperada, e o teste pára também.
 */
class HomepagePerRoleTest extends TestCase
{
    use RefreshDatabase;

    /** Papel → componente Inertia da página inicial. null = sai da sessão. */
    private const EXPECTED_PAGE = [
        'SuperAdmin' => 'Homepage/CEO',
        'Consultant' => 'Homepage/Consultant',
        'TeamDirector' => 'Homepage/TeamDirector',
        'JuniorDistrictDirector' => 'Homepage/JuniorDistrictDirector',
        'Coordinator' => 'Homepage/Coordinator',
        'NationalCoordinator' => 'Homepage/NationalCoordinator',
        'FinancialDirector' => 'Homepage/FinancialDirector',
        'OperationsDirector' => 'Homepage/OperationsDirector',
        'AdministrativeCoordinator' => 'Homepage/AdministrativeCoordinator',
        'MarketingDirector' => 'Homepage/MarketingDirector',
        '3D Designer' => 'Homepage/3DDesigner',
        'CEO' => 'Homepage/CEO',
        'AcademyDirector' => 'Homepage/AcademyDirector',
        'Trainer' => 'Homepage/Trainer',
        'Trainee' => 'Homepage/Trainee',
        'CreditManager' => 'Homepage/CreditManager',
        'CreditTeamManager' => 'Homepage/CreditTeamManager',
        'Inactive' => null,
        'NorthCoordinator' => 'Homepage/NorthCoordinator',
        'SouthCoordinator' => 'Homepage/SouthCoordinator',
        'RealEstateManager' => 'Homepage/RealEstateManager',
        'RealEstateAgent' => 'Homepage/RealEstateAgent',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        // LF-100361 — o email dos processos vem desligado por omissão; o fixture
        // foi gerado com ele ligado (como no HomepageCardRouteCoherenceTest), para
        // o envelope entrar nos cartões percorridos.
        config(['process_email.enabled' => true]);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        // LF-100361 — os painéis /painel/* leem estes estados (sem eles, 500).
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);
    }

    private function userWithRole(?string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        if ($role !== null) {
            $user->assignRole($role);
        }

        // LF-100361 — as rotas do formando recusam («Não é formando») quem não
        // tem registo de formando: o papel sozinho não chega para as percorrer.
        if ($role === 'Trainee') {
            $candidate = AcademyCandidate::create([
                'nome_completo' => $user->name,
                'email' => $user->email,
                'contacto' => '910000000',
                'cargo_pretendido' => 'Consultor',
                'status' => 'registered',
            ]);
            AcademyTrainee::create([
                'candidate_id' => $candidate->id,
                'user_id' => $user->id,
                'registration_date' => now()->toDateString(),
                'status' => 'in_training',
            ]);
        }

        return $user;
    }

    /** @return array{0: string, 1: array, 2: array} componente, routeAccess e todas as props entregues */
    private function homepageFor(User $user): array
    {
        $component = null;
        $access = null;
        $props = [];
        $this->actingAs($user)->get(route('homepage'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$component, &$access, &$props) {
                $component = $page->toArray()['component'];
                $props = $page->toArray()['props'];
                $access = $props['routeAccess'] ?? null;
            });

        return [$component, $access, $props];
    }

    public function test_every_seeded_role_opens_its_own_homepage(): void
    {
        $roles = \Spatie\Permission\Models\Role::pluck('name')->all();
        $this->assertEqualsCanonicalizing(array_keys(self::EXPECTED_PAGE), $roles,
            'o RolesSeeder mudou: decida a página inicial do papel e acrescente-o a EXPECTED_PAGE');

        $opened = [];
        foreach (self::EXPECTED_PAGE as $role => $expected) {
            if ($expected === null) {
                continue; // Inactive: ver o teste próprio
            }
            [$component] = $this->homepageFor($this->userWithRole($role));
            $this->assertSame($expected, $component, "{$role}: página inicial errada");
            $this->assertFileExists(resource_path("js/Pages/{$component}.jsx"));
            $opened[] = $role;
        }

        // Âncora: os quatro que davam 500 (menos Inactive) estão entre os que abriram.
        foreach (['NorthCoordinator', 'SouthCoordinator', 'RealEstateManager'] as $role) {
            $this->assertContains($role, $opened);
        }
        $this->assertCount(count(self::EXPECTED_PAGE) - 1, $opened);
    }

    public function test_3d_designer_homepage_exposes_only_its_visual_assets_permission(): void
    {
        config()->set('services.mida.visual_assets_enabled', true);
        $designer = $this->userWithRole('3D Designer');

        $this->actingAs($designer)->get(route('homepage'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Homepage/3DDesigner')
                ->where('canManageMidaVisualAssets', true));

        $this->assertSame('/admin/mida-assets', route('admin.mida-assets.index', [], false));
        $this->actingAs($designer)->get(route('admin.mida-assets.index'))->assertOk();
        // Negado por omissão (VisualDesignerAccess): fora da lista, 403.
        $this->actingAs($designer)->get(route('admin.general-settings.index'))->assertForbidden();

        $consultant = $this->userWithRole('Consultant');
        $this->actingAs($consultant)->get(route('homepage'))
            ->assertInertia(fn (Assert $page) => $page->where('canManageMidaVisualAssets', false));
        $this->actingAs($consultant)->get(route('admin.mida-assets.index'))->assertForbidden();
    }

    public function test_inactive_user_with_a_live_session_is_logged_out_with_the_login_message(): void
    {
        $user = $this->userWithRole('Inactive');
        $this->actingAs($user);
        $this->assertAuthenticatedAs($user);

        $this->get(route('homepage'))
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors(['email' => HomepageController::INACTIVE_MESSAGE]);

        $this->assertGuest();
    }

    public function test_the_logout_message_is_the_one_the_login_shows(): void
    {
        // A mesma frase nas duas portas: se o login a mudar, esta muda também.
        $src = file_get_contents(app_path('Http/Requests/Auth/LoginRequest.php'));
        $this->assertStringContainsString("'".HomepageController::INACTIVE_MESSAGE."'", $src);
    }

    public function test_a_role_without_a_page_gets_the_fallback_instead_of_500(): void
    {
        // Âncora: um papel com página recebe a sua.
        $this->assertSame('CEO', HomepageController::pageFor('CEO'));
        $this->assertSame('RealEstateManager', HomepageController::pageFor('RealEstateManager'));
        $this->assertSame('3DDesigner', HomepageController::pageFor('3DDesigner'));

        $this->assertSame(HomepageController::FALLBACK_PAGE, HomepageController::pageFor('PapelSemPagina'));
        $this->assertSame(HomepageController::FALLBACK_PAGE, HomepageController::pageFor(''));
        $this->assertSame(HomepageController::FALLBACK_PAGE, HomepageController::pageFor('../Auth/Login'));
        $this->assertFileExists(resource_path('js/Pages/Homepage/'.HomepageController::FALLBACK_PAGE.'.jsx'));

        // Um utilizador sem papel nenhum: antes 'Homepage/' → 500.
        [$component] = $this->homepageFor($this->userWithRole(null));
        $this->assertSame('Homepage/'.HomepageController::FALLBACK_PAGE, $component);
    }

    /**
     * LF-100361 — o ficheiro tem TODOS os papéis com página inicial: um papel
     * novo no seeder (EXPECTED_PAGE) sem entrada no ficheiro não passa em
     * branco, e a página do ficheiro é a que o servidor entrega.
     */
    public function test_the_card_fixture_covers_every_role_that_has_a_homepage(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/fixtures/homepage_role_cards.json')), true)['roles'];

        $withPage = array_keys(array_filter(self::EXPECTED_PAGE));
        $this->assertEqualsCanonicalizing($withPage, array_keys($fixture),
            'homepage_role_cards.json tem de ter exatamente os papéis com página inicial (regenere a entrada do papel novo)');

        foreach ($fixture as $role => $spec) {
            $this->assertSame(self::EXPECTED_PAGE[$role], $spec['page'], "{$role}: página do ficheiro");
        }
    }

    /**
     * Cartões que a página desenha e a rota NÃO abre — defeitos de produto que
     * o LF-100361 encontrou ao alargar o percurso a todos os papéis. É um
     * trabalho só de testes: regista-os (papel|rota => estado HTTP) em vez de os
     * corrigir. A lista é exata: um cartão novo que divirja pára o teste, e um
     * daqui que passe a abrir também (para sair da lista).
     *
     * «Documentos» da Academia (/academy/documentos) dá 500 quando há formadores
     * ativos e nenhum formando: AcademyDocumentsController::getAcademyUsers faz
     * merge() de uma Eloquent\Collection vazia (o map() dos formandos, sem
     * modelos, não converte para Collection base) com arrays, e o merge() chama
     * getKey() em cada item.
     */
    private const KNOWN_DIVERGENCES = [
        'CEO|academy.documents.index' => 500,
        'Coordinator|academy.documents.index' => 500,
        'OperationsDirector|academy.documents.index' => 500,
        'SuperAdmin|academy.documents.index' => 500,
    ];

    /**
     * Rotas que «abrem» redirecionando para o ecrã certo do próprio fluxo (não
     * para a página inicial ou o login): rota => caminho de destino.
     */
    private const OPENS_BY_REDIRECT = [
        'proposal.start-funding' => '/proposta/financiamentos/primeiro-titular',
        // O Gestor de Crédito aterra no painel de crédito.
        'dashboard' => '/painel/credito',
    ];

    /** Estado + destino do redirect (ou a mensagem do 5xx), para a falha dizer porquê. */
    private function visitReport(User $user, string $routeName): array
    {
        $response = $this->actingAs($user)->get(route($routeName));
        $status = $response->status();

        if ($status >= 200 && $status < 300) {
            return [true, (string) $status];
        }

        if ($response->isRedirect()) {
            $to = (string) parse_url((string) $response->headers->get('Location'), PHP_URL_PATH);
            $ok = (self::OPENS_BY_REDIRECT[$routeName] ?? null) === $to;

            return [$ok, "{$status} → {$to}"];
        }

        $why = '';
        if ($status >= 500) {
            try {
                $this->withoutExceptionHandling()->actingAs($user)->get(route($routeName));
            } catch (\Throwable $e) {
                $why = ' ('.class_basename($e).': '.mb_substr($e->getMessage(), 0, 120).')';
            }
            $this->withExceptionHandling();
        }

        return [false, $status.$why];
    }

    /**
     * A metade PHP de tests/js/homepageRoleCards.test.mjs: o servidor entrega a
     * cada um dos papéis do ficheiro o routeAccess e as props do ficheiro, e cada
     * rota que a página desenha abre-lhe (2xx, ou o redirect do próprio fluxo).
     */
    public function test_every_card_drawn_for_the_new_pages_is_a_route_the_role_opens(): void
    {
        $fixture = json_decode(file_get_contents(base_path('tests/fixtures/homepage_role_cards.json')), true)['roles'];
        $this->assertNotEmpty($fixture);

        $checked = 0;
        $failures = [];
        foreach ($fixture as $role => $spec) {
            $user = $this->userWithRole($role);
            [$component, $access, $props] = $this->homepageFor($user);
            $this->assertSame($spec['page'], $component, $role);
            $this->assertSame($spec['routeAccess'], $access, "{$role}: routeAccess diferente do ficheiro");
            foreach ($spec['props'] as $name => $value) {
                $this->assertSame($value, $props[$name] ?? null, "{$role}: prop {$name} diferente do ficheiro");
            }

            foreach (array_unique($spec['routes']) as $routeName) {
                [$opens, $report] = $this->visitReport($user, $routeName);
                $checked++;
                if (! $opens) {
                    $failures["{$role}|{$routeName}"] = $report;
                }
            }
        }

        $this->assertSame(self::KNOWN_DIVERGENCES, array_map('intval', $failures),
            'cartões desenhados cuja rota recusa o papel: '.json_encode($failures, JSON_UNESCAPED_UNICODE));
        $this->assertGreaterThan(0, $checked);
        // O Gestor de Imobiliário entra na gestão de imóveis — é para isso que tem página.
        $this->assertContains('admin.houses.index', $fixture['RealEstateManager']['routes']);
        $this->assertTrue($fixture['RealEstateManager']['routeAccess']['housingManagement']);
    }
}
