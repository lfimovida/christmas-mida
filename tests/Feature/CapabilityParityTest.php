<?php

namespace Tests\Feature;

use App\Http\Controllers\AcademyTraineeFormacaoController;
use App\Http\Controllers\ComissoesController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DevReminderDebugController;
use App\Http\Controllers\HomepageController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\OrganogramaController;
use App\Http\Controllers\PostTrainingFollowupController;
use App\Http\Controllers\RealEstateAgentController;
use App\Http\Controllers\RealEstateProcessController;
use App\Http\Controllers\StaffController;
use App\Http\Middleware\BlockNationalCoordinator;
use App\Http\Middleware\CreditSimulatorSettingsAccess;
use App\Http\Middleware\DashboardAccess;
use App\Http\Middleware\DocumentsManagementAccess;
use App\Http\Middleware\EmailSettingsAccess;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\HousingManagementAccess;
use App\Http\Middleware\ManualManagementAccess;
use App\Http\Middleware\NewsManagementAccess;
use App\Http\Middleware\RequiredDocumentsSettingsAccess;
use App\Http\Middleware\RoleMiddleware;
use App\Http\Middleware\StaffManagementAccess;
use App\Models\GeneralSetting;
use App\Models\Lead;
use App\Models\RealEstateProcess;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Policies\MidaMeetingFinancePolicy;
use App\Policies\MidaMeetingPolicy;
use App\Services\Commissions\GenericCommissionMethods;
use App\Services\Reminders\AtRiskPolicyService;
use App\Services\Reminders\ClientContactVisibility;
use App\Support\AcademyRecordScope;
use App\Support\Capabilities\CapabilityCatalogue;
use App\Support\Capabilities\RouteCapabilities;
use App\Support\HomepageNavigationAccess;
use App\Support\IdentityDocumentAccess;
use App\Support\MidaAccess;
use App\Support\MidaMeetingAccess;
use App\Support\OrganogramaAccess;
use App\Support\ProcessEmailAccess;
use App\Support\ProcessManagementAccess;
use App\Support\ReviewProposalsAccess;
use App\Support\VisibilityScope;
use App\Support\VisualDesignerAccess;
use Database\Seeders\CapabilitiesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

/**
 * LF-100495 (fase 0 do épico LF-100397) — a rede de segurança da migração de
 * papéis para capacidades.
 *
 * Para cada papel × cada rota guardada por papel (a lista sai do router, não
 * de uma lista escrita à mão), corre as guardas de HOJE (os middlewares reais
 * da rota) e compara com `$user->can(<capacidade>)` depois do
 * CapabilitiesSeeder. O mesmo para as guardas que não são de rota (classes
 * *Access, constantes *_ROLES), para o `routeAccess` partilhado pelo Inertia,
 * para as listas do permissions.js e para os atributos do papel.
 *
 * Tem de estar verde antes e depois de cada PR de área: quando uma área troca
 * `role:A|B` por `can:x`, a resposta por papel não muda.
 *
 * O SuperAdmin também se compara por `can()`: desde a decisão do André
 * (07/10) o Gate::before do AppServiceProvider só lhe dá o «sim» automático
 * fora do catálogo. Ver test_superadmin_answers_catalogue_capabilities_from_its_matrix.
 */
class CapabilityParityTest extends TestCase
{
    use RefreshDatabase;

    /** As guardas por papel que correm na própria rota. */
    private const ROUTE_GATES = [
        RoleMiddleware::class,
        DashboardAccess::class,
        StaffManagementAccess::class,
        HousingManagementAccess::class,
        DocumentsManagementAccess::class,
        EmailSettingsAccess::class,
        ManualManagementAccess::class,
        NewsManagementAccess::class,
        BlockNationalCoordinator::class,
        CreditSimulatorSettingsAccess::class,
        RequiredDocumentsSettingsAccess::class,
        // `can:<capacidade>`: a guarda que os PRs de área põem no lugar do
        // `role:`. Sem ela, uma rota migrada saía da comparação.
        Authorize::class,
    ];

    /** routeAccess (HandleInertiaRequests) => capacidade. */
    private const ROUTE_ACCESS = [
        'reviewProposals' => 'propostas.rever',
        'ranking' => 'ranking.ver',
        'documents' => 'documentos.ver',
        'calendar' => 'calendario.ver',
        'dashboardLeads' => 'leads.painel',
        'housingManagement' => 'imobiliario.gerir',
        'processes' => 'processos.ver',
        'organograma' => 'organograma.ver',
        'realEstateProcesses' => 'imobiliario.processos',
        'commissionsFinancial' => 'comissoes.ver_financeiro',
        'dashboardTeam' => 'paineis.equipa',
        'pdeadsEligible' => 'financeira.pdeads',
        'financialEscriturados' => 'financeira.escriturados',
        'generateCommissions' => 'comissoes.gerar',
        'rvsSync' => 'rvs.sincronizar',
        'paymentsInternal' => 'pagamentos.internos',
        'paymentsConsultant' => 'pagamentos.consultores',
        'consultantContracts' => 'contratos_consultores.gerir',
        'processEmail' => 'email_processos.usar',
        'midaMeetings' => 'mida.reunioes',
        'midaMeetingFinance' => 'mida.reunioes_financeiro',
        // LF-1161: o formando, ou quem foi convertido e tem contrato assinado
        // (users.academy_contract_id, qualquer cargo). A parte por PAPEL é o
        // formando = academia.formando; a do convertido não é de papel e os
        // utilizadores deste teste não têm contrato.
        'myContract' => 'academia.formando',
        // LF-1558 — Marketing → Estúdio (Configurações Gerais).
        'marketingStudio' => 'marketing.estudio',
        // LF-1656 — AccountingAccess (com a flag ligada no setUp).
        'accounting' => 'contabilidade.pacote',
    ];

    /** permissions.js => capacidade (isCEO é identidade do papel, não capacidade). */
    private const PERMISSIONS_JS = [
        'hasStaffManagementAccess' => 'staff.gerir',
        'hasRecruitmentAccess' => 'recrutamento.ver',
        'hasNewsManagementAccess' => 'admin.noticias',
        'hasDocumentsManagementAccess' => 'admin.vales',
        'hasHousingManagementAccess' => 'imobiliario.gerir',
    ];

    /**
     * Divergências que JÁ existem hoje entre o permissions.js e o servidor. A
     * capacidade segue o servidor (é quem recusa); o teste fixa a diferença
     * para que, quando alguém a corrigir, esta lista diminua.
     */
    private const PERMISSIONS_JS_KNOWN_DIVERGENCES = [
        // O cartão aparece ao Coordenador e ao Coordenador Nacional; a rota
        // (HousingManagementAccess::ROLES) manda-os para a página inicial.
        'hasHousingManagementAccess' => ['Coordinator', 'NationalCoordinator'],
    ];

    /** @var array<string, User> papel => utilizador só com esse papel */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(CapabilitiesSeeder::class);

        // As guardas que dependem de uma flag de instalação respondem pelo
        // papel quando a flag está ligada.
        config(['process_email.enabled' => true, 'services.mida.enabled' => true, 'services.marketing_studio.enabled' => true, 'features.accounting' => true]);

        foreach ($this->roleNames() as $role) {
            $user = User::factory()->create();
            $user->forceFill(['can_access_insurance' => true])->save();
            $user->assignRole($role);
            $this->users[$role] = $user->fresh();
        }
    }

    // ------------------------------------------------------------ catálogo

    public function test_the_catalogue_is_well_formed(): void
    {
        $names = CapabilityCatalogue::names();

        // O desenho estimou 60–90 para a fase 0; os PRs de área (ferramentas da
        // Mida, avanço de etapa, âmbitos) vão acrescentar. O teto só existe para
        // um catálogo que explode (uma capacidade por rota) dar nas vistas.
        $this->assertGreaterThanOrEqual(60, count($names));
        $this->assertLessThanOrEqual(150, count($names));

        foreach (CapabilityCatalogue::CAPABILITIES as $name => $description) {
            $this->assertMatchesRegularExpression('/^[a-z_]+\.[a-z_]+$/', $name);
            $this->assertNotSame('', trim($description), "{$name} sem descrição");
        }
    }

    public function test_the_matrix_and_the_attributes_cover_exactly_the_catalogue_and_the_roles(): void
    {
        $this->assertEqualsCanonicalizing(CapabilityCatalogue::names(), array_keys(CapabilitiesSeeder::GRANTS));

        $roles = $this->roleNames();
        foreach (CapabilitiesSeeder::GRANTS as $capability => $granted) {
            $this->assertSame([], array_values(array_diff($granted, $roles)), "{$capability} cita um papel que não existe");
            $this->assertSame(array_values(array_unique($granted)), array_values($granted), "{$capability} repete um papel");
        }

        $this->assertEqualsCanonicalizing($roles, array_keys(CapabilitiesSeeder::ATTRIBUTES));
    }

    /**
     * run() grava as definições de Definições Gerais por cima destes literais;
     * sem isto, mudar um literal não punha nada a vermelho.
     */
    public function test_the_literals_that_run_overrides_equal_the_code_defaults(): void
    {
        $this->assertEqualsCanonicalizing(MidaAccess::DEFAULT_ROLES, CapabilitiesSeeder::GRANTS['mida.usar']);
        $this->assertEqualsCanonicalizing(['CEO', 'SuperAdmin'], CapabilitiesSeeder::GRANTS['mida.reunioes']);
        $this->assertEqualsCanonicalizing(['CEO', 'SuperAdmin'], CapabilitiesSeeder::GRANTS['mida.reunioes_financeiro']);
        $this->assertEqualsCanonicalizing(['CEO', 'SuperAdmin'], MidaMeetingAccess::roles());
        $this->assertEqualsCanonicalizing(ProcessEmailAccess::DEFAULT_ROLES, CapabilitiesSeeder::GRANTS['email_processos.usar']);
        $this->assertEqualsCanonicalizing(\App\Support\MarketingStudioAccess::DEFAULT_ROLES, CapabilitiesSeeder::GRANTS['marketing.estudio']);
        GeneralSetting::updateOrCreate(['key' => MidaMeetingAccess::SETTING_KEY], ['value' => json_encode(['Consultant']), 'type' => 'json']);
        $this->assertSame(['Consultant'], MidaMeetingAccess::roles());

        foreach (CapabilitiesSeeder::ATTRIBUTES as $role => $attributes) {
            $this->assertSame(VisibilityScope::DEFAULTS[$role] ?? null, $attributes['visibility_scope'], "{$role}.visibility_scope");
        }
    }

    public function test_meeting_capability_copies_follow_existing_role_settings_and_policies(): void
    {
        foreach ($this->users as $user) {
            $this->assertSame(app(MidaMeetingPolicy::class)->viewAny($user)->allowed(), $this->capabilityAnswer($user, 'mida.reunioes'));
            $this->assertSame(app(MidaMeetingFinancePolicy::class)->viewAny($user)->allowed(), $this->capabilityAnswer($user, 'mida.reunioes_financeiro'));
        }
        GeneralSetting::updateOrCreate(['key' => MidaMeetingAccess::SETTING_KEY], ['value' => json_encode(['Consultant']), 'type' => 'json']);
        $this->seed(CapabilitiesSeeder::class);
        foreach ($this->users as $role => $user) {
            $this->assertSame($role === 'Consultant', $this->capabilityAnswer($user->fresh(), 'mida.reunioes'));
            $this->assertSame($role === 'Consultant', app(MidaMeetingPolicy::class)->viewAny($user)->allowed());
        }
    }

    /**
     * LF-100454: quem vê a caixa de email é a definição «Quem vê a caixa de
     * email» (por omissão CEO e SuperAdmin). A capacidade é uma cópia dela,
     * como a mida.reunioes: gravar a definição e correr o seeder muda as duas.
     */
    public function test_process_email_capability_copies_the_mailbox_setting(): void
    {
        GeneralSetting::updateOrCreate(['key' => ProcessEmailAccess::SETTING_KEY], ['value' => json_encode(['CreditTeamManager', 'CreditManager']), 'type' => 'json']);
        $this->seed(CapabilitiesSeeder::class);

        foreach ($this->users as $role => $user) {
            $user = $user->fresh();
            $this->assertSame(in_array($role, ['CreditTeamManager', 'CreditManager'], true), ProcessEmailAccess::canUseMailbox($user), "{$role} hoje");
            $this->assertSame(ProcessEmailAccess::canUseMailbox($user), $this->capabilityAnswer($user, 'email_processos.usar'), $role);
        }
    }

    /**
     * LF-1558: quem entra no Estúdio é a definição marketing_studio_roles; a
     * capacidade marketing.estudio é uma cópia dela, como a email_processos.usar.
     */
    public function test_marketing_studio_capability_copies_the_studio_setting(): void
    {
        GeneralSetting::updateOrCreate(['key' => \App\Support\MarketingStudioAccess::ROLES_KEY], ['value' => json_encode(['Consultant']), 'type' => 'json']);
        $this->seed(CapabilitiesSeeder::class);

        foreach ($this->users as $role => $user) {
            $user = $user->fresh();
            $this->assertSame($role === 'Consultant', \App\Support\MarketingStudioAccess::allows($user), "{$role} hoje");
            $this->assertSame(\App\Support\MarketingStudioAccess::allows($user), $this->capabilityAnswer($user, 'marketing.estudio'), $role);
        }
    }

    /**
     * mida.usar, email_processos.usar, mida.reunioes e roles.visibility_scope
     * são cópias de definições que continuam editáveis em Definições Gerais
     * (mida_visible_roles, process_email_access_roles,
     * mida_meetings_access_roles, visibility_scope_by_role). Até a fase 2
     * substituir as definições, a fonte de verdade é a página e ninguém pode
     * ler as cópias.
     */
    public function test_nothing_reads_the_setting_backed_copies_before_phase_2(): void
    {
        $patterns = [
            '/[\'"]mida\.usar[\'"]/',
            '/[\'"]email_processos\.usar[\'"]/',
            // LF-1558 — cópia de marketing_studio_roles (Configurações Gerais).
            '/[\'"]marketing\.estudio[\'"]/',
            '/->visibility_scope\b/',
            '/roles\.visibility_scope/',
            '/(pluck|value|where|whereIn|select|orderBy|get|getAttribute|getRawOriginal|only)\(\s*[\'"]visibility_scope[\'"]/',
            // $role['visibility_scope'], $roles[0]['visibility_scope'] (PHP)
            '/\$\w*roles?\w*(\[[^\]]*\])*\[\s*[\'"]visibility_scope[\'"]\s*\]/i',
            // role.visibility_scope, role?.visibility_scope, role["visibility_scope"] (JS)
            '/\brole\??\.visibility_scope\b/i',
            '/\brole\??\.?\[\s*[\'"]visibility_scope[\'"]\s*\]/i',
        ];
        $readers = [];

        foreach ([app_path(), base_path('routes'), resource_path('js'), resource_path('views')] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = $file->getPathname();
                if (! preg_match('/\.(php|js|jsx)$/', $path) || str_contains($path, 'Support/Capabilities/')) {
                    continue;
                }
                $source = file_get_contents($path);
                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $source)) {
                        $readers[] = str_replace(base_path().'/', '', $path)." ({$pattern})";
                    }
                }
            }
        }

        $this->assertSame([], $readers, "Código que lê uma cópia de uma definição antes da fase 2:\n".implode("\n", $readers));
    }

    /** /registrar mandava Role::all() inteiro ao browser: os atributos do papel iam junto. */
    public function test_the_register_page_sends_only_the_role_fields_it_uses(): void
    {
        $this->actingAs($this->users['SuperAdmin'])
            ->get(route('register'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Auth/Register')
                ->has('roles', count($this->users), fn (AssertableInertia $role) => $role
                    ->hasAll(['id', 'name', 'display_name'])
                    ->etc()
                    ->missingAll(['visibility_scope', 'homepage', 'hierarchy_level', 'commission_plan', 'guard_name'])));
    }

    public function test_the_seeder_is_idempotent_and_leaves_permissions_outside_the_catalogue_alone(): void
    {
        $designer = Role::findByName(VisualDesignerAccess::ROLE, CapabilityCatalogue::GUARD);
        $designer->givePermissionTo(Permission::findOrCreate('manage mida visual assets', CapabilityCatalogue::GUARD));
        $before = $this->matrix();

        $this->seed(CapabilitiesSeeder::class);

        $this->assertSame($before, $this->matrix());
        $this->assertTrue($designer->fresh()->hasPermissionTo('manage mida visual assets'));
        $this->assertSame(count(CapabilityCatalogue::names()), Permission::whereIn('name', CapabilityCatalogue::names())->count());
    }

    public function test_every_capability_is_checked_against_code_that_decides_today(): void
    {
        $covered = array_merge(
            array_values(array_filter(array_map(fn (Route $r) => RouteCapabilities::for($r), $this->guardedRoutes()))),
            array_keys($this->nonRouteChecks()),
        );

        $this->assertSame(
            [],
            array_values(array_diff(CapabilityCatalogue::names(), $covered)),
            'Capacidade(s) que nenhuma comparação com o código de hoje verifica: ou se liga a uma guarda, ou sai do catálogo.',
        );
    }

    // ---------------------------------------------------------------- rotas

    public function test_every_role_guarded_route_maps_to_a_catalogued_capability(): void
    {
        $routes = $this->guardedRoutes();
        $this->assertGreaterThan(200, count($routes), 'A lista de rotas guardadas veio vazia: o teste não estaria a ver nada.');

        $unmapped = [];
        foreach ($routes as $route) {
            $key = RouteCapabilities::key($route);
            if (in_array($key, RouteCapabilities::OPEN, true)) {
                continue;
            }
            $capability = RouteCapabilities::for($route);
            if ($capability === null || CapabilityCatalogue::describe($capability) === null) {
                $unmapped[] = $key;
            }
        }

        $this->assertSame([], $unmapped, "Rota(s) guardada(s) por papel sem capacidade em RouteCapabilities::MAP:\n".implode("\n", $unmapped));
    }

    public function test_every_role_answers_the_same_on_every_guarded_route(): void
    {
        $routes = $this->guardedRoutes();

        $this->assertGreaterThan(4000, count($routes) * count($this->users));
        $mismatches = $this->routeMismatches($routes);
        $this->assertSame([], $mismatches, "Papel × rota com resposta diferente:\n".implode("\n", $mismatches));
    }

    /**
     * Uma rota que um PR de área passou para `can:x` continua guardada (o
     * Authorize conta como guarda) e a sua linha em RouteCapabilities::MAP
     * fica: o `can:` tem de pedir a capacidade dessa linha.
     */
    public function test_every_can_route_asks_for_the_capability_of_its_map_line(): void
    {
        $wrong = $this->canMismatches($this->guardedRoutes());

        $this->assertSame([], $wrong, "Rota(s) com `can:` diferente da linha em RouteCapabilities::MAP:\n".implode("\n", $wrong));
    }

    /**
     * Um `can:` com forma de capacidade (`area.verbo`) que não está no catálogo
     * — um erro de escrita, ou uma capacidade posta na rota antes de entrar no
     * catálogo — não conta como guarda (gatesOf), a rota sairia da comparação e
     * o Gate::before deixava o SuperAdmin entrar. Por isso pára aqui.
     */
    public function test_no_route_asks_can_for_a_capability_outside_the_catalogue(): void
    {
        $unknown = $this->unknownCapabilityCans(RouteFacade::getRoutes()->getRoutes());

        $this->assertSame([], $unknown, "`can:` com uma capacidade que não está no catálogo:\n".implode("\n", $unknown));
    }

    public function test_a_typo_in_a_can_capability_is_caught(): void
    {
        $route = RouteFacade::getRoutes()->getByName('pdeads.eligible');
        $this->switchToCan($route, 'financeira.pdead');

        $this->assertNotContains($route, $this->guardedRoutes(), 'Premissa: o can: desconhecido não é guarda.');
        $this->assertSame(['pdeads.eligible: can:financeira.pdead'], $this->unknownCapabilityCans([$route]));
    }

    /**
     * Sonda (sem trocar rotas reais): passa commissions.generate de
     * `role:CEO|FinancialDirector` para `can:comissoes.gerar` só dentro do
     * teste e prova que a rota continua na comparação, que o `can:` errado é
     * apanhado e que ninguém muda de resposta — o SuperAdmin incluído, que o
     * `role:` recusa e o `can:` tem de continuar a recusar.
     */
    public function test_a_route_switched_to_can_stays_in_the_comparison(): void
    {
        $route = RouteFacade::getRoutes()->getByName('commissions.generate');
        $this->assertNotNull($route);
        $superAdmin = $this->users['SuperAdmin'];
        $before = array_map(fn (User $u) => $this->passesRouteGuardsToday($route, $u), $this->users);
        $this->assertFalse($before['SuperAdmin'], 'Premissa: o role:CEO|FinancialDirector recusa o SuperAdmin.');

        $this->switchToCan($route, 'comissoes.gerar');

        $this->assertContains($route, $this->guardedRoutes(), 'Uma rota com `can:` saiu da comparação.');
        $this->assertSame([[Authorize::class, ['comissoes.gerar']]], $this->gatesOf($route));
        $this->assertSame([], $this->canMismatches([$route]));
        $this->assertSame([], $this->routeMismatches([$route]));
        $this->assertSame($before, array_map(fn (User $u) => $this->passesRouteGuardsToday($route, $u), $this->users));
        $this->assertFalse($this->passesRouteGuardsToday($route, $superAdmin));

        $this->switchToCan($route, 'comissoes.pagar');

        $this->assertSame(['commissions.generate: can:comissoes.pagar, MAP comissoes.gerar'], $this->canMismatches([$route]));
    }

    /**
     * Decisão do André (07/10): nas capacidades do catálogo o SuperAdmin
     * responde pela sua matriz; fora dele (policies, «manage mida visual
     * assets», qualquer outra habilidade) mantém o «sim» automático de sempre.
     */
    public function test_superadmin_answers_catalogue_capabilities_from_its_matrix(): void
    {
        $superAdmin = $this->users['SuperAdmin'];

        foreach (CapabilityCatalogue::names() as $capability) {
            $this->assertSame($superAdmin->hasPermissionTo($capability), $superAdmin->can($capability), $capability);
        }
        $this->assertFalse($superAdmin->can('comissoes.gerar'));
        $this->assertTrue($superAdmin->can('admin.definicoes_gerais'));

        // Fora do catálogo: a resposta de hoje.
        Permission::findOrCreate('manage mida visual assets', CapabilityCatalogue::GUARD);
        $this->assertFalse($superAdmin->hasPermissionTo('manage mida visual assets'));
        $this->assertTrue($superAdmin->can('manage mida visual assets'));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('habilidade-que-ninguem-definiu'));
        $this->assertFalse($this->users['CEO']->can('manage mida visual assets'));
        $this->assertFalse(Gate::forUser($this->users['CEO'])->allows('habilidade-que-ninguem-definiu'));
    }

    // ------------------------------------------------------- fora das rotas

    public function test_every_role_answers_the_same_as_the_access_classes_and_role_lists(): void
    {
        $mismatches = [];

        foreach ($this->nonRouteChecks() as $capability => $today) {
            foreach ($this->users as $role => $user) {
                $old = (bool) $today($user);
                $new = $this->capabilityAnswer($user, $capability);
                if ($old !== $new) {
                    $mismatches[] = sprintf('%s × %s: hoje %s, capacidade %s', $role, $capability, $old ? 'sim' : 'não', $new ? 'sim' : 'não');
                }
            }
        }

        $this->assertSame([], $mismatches, "Papel × capacidade com resposta diferente:\n".implode("\n", $mismatches));
    }

    public function test_every_role_gets_the_same_route_access_props_as_its_capabilities(): void
    {
        $mismatches = [];

        foreach ($this->users as $role => $user) {
            // O Inativo nunca chega aqui: EnsureUserIsActive desliga-o antes do Inertia.
            if ($role === 'Inactive') {
                continue;
            }
            $request = Request::create('/');
            $request->setUserResolver(fn () => $user);
            $request->setLaravelSession(app('session.store'));
            $shared = app(HandleInertiaRequests::class)->share($request)['routeAccess'];

            $this->assertEqualsCanonicalizing(array_keys(self::ROUTE_ACCESS), array_keys($shared), 'routeAccess mudou de chaves: mapear a nova em ROUTE_ACCESS.');

            foreach (self::ROUTE_ACCESS as $key => $capability) {
                $new = $this->capabilityAnswer($user, $capability) && ! VisualDesignerAccess::restricts($user);
                // LF-100694: o cartão também pede a condição de equipa, que é por
                // pessoa e não de papel (estes utilizadores não têm equipa).
                if ($key === 'organograma') {
                    $new = $new && OrganogramaAccess::passesTeamCondition($user);
                }
                if ((bool) $shared[$key] !== $new) {
                    $mismatches[] = "{$role} × routeAccess.{$key} ({$capability})";
                }
            }
        }

        $this->assertSame([], $mismatches, "routeAccess diferente da capacidade:\n".implode("\n", $mismatches));
    }

    public function test_permissions_js_lists_match_the_capabilities_except_the_known_divergences(): void
    {
        $lists = $this->permissionsJsLists();

        $this->assertEqualsCanonicalizing(
            array_keys(self::PERMISSIONS_JS),
            array_keys($lists),
            'permissions.js ganhou ou perdeu uma lista de papéis: mapeá-la em PERMISSIONS_JS.',
        );

        foreach (self::PERMISSIONS_JS as $function => $capability) {
            $granted = CapabilitiesSeeder::GRANTS[$capability];
            $extra = array_values(array_diff($lists[$function], $granted));
            $missing = array_values(array_diff($granted, $lists[$function]));

            $this->assertSame([], $missing, "{$function} esconde {$capability} a papéis que a têm");
            $this->assertEqualsCanonicalizing(
                self::PERMISSIONS_JS_KNOWN_DIVERGENCES[$function] ?? [],
                $extra,
                "{$function} mostra {$capability} a papéis que o servidor recusa",
            );
        }
    }

    // ---------------------------------------------------------- atributos

    public function test_role_attributes_match_what_the_code_decides_today(): void
    {
        $plans = array_map(
            fn (string $class) => Str::snake(Str::beforeLast(class_basename($class), 'Commission')),
            GenericCommissionMethods::getCommissionClasses(),
        );

        foreach ($this->users as $roleName => $user) {
            $role = Role::findByName($roleName, CapabilityCatalogue::GUARD);

            $this->assertSame(HomepageController::pageFor(HomepageController::homepageRole($roleName)), $role->homepage, "{$roleName}.homepage");
            // Só os papéis da definição têm valor; null = não governado por ela
            // (VisibilityScope::for() diz «rede_inteira», mas isso NÃO é o
            // âmbito das linhas: ver ProcessManagementAccess::proposalsQuery).
            $this->assertSame(
                array_key_exists($roleName, VisibilityScope::ROLES) ? VisibilityScope::for($user) : null,
                $role->visibility_scope,
                "{$roleName}.visibility_scope",
            );
            $this->assertSame(StaffController::ROLE_RANKS[$roleName], (int) $role->hierarchy_level, "{$roleName}.hierarchy_level");
            $this->assertSame($plans[$roleName] ?? null, $role->commission_plan, "{$roleName}.commission_plan");
            $this->assertSame(
                in_array($roleName, VisibilityScope::NARROWER_ROLES, true),
                $role->hierarchy_level >= 9,
                "{$roleName}: NARROWER_ROLES devia ser exatamente o nível >= 9",
            );
        }
    }

    // ------------------------------------------------------------- apoio

    /** @return list<string> */
    private function roleNames(): array
    {
        return Role::where('guard_name', CapabilityCatalogue::GUARD)->orderBy('name')->pluck('name')->all();
    }

    /** @return array<string, list<string>> */
    private function matrix(): array
    {
        return Role::with('permissions')->orderBy('name')->get()
            ->mapWithKeys(fn (Role $r) => [$r->name => $r->permissions->pluck('name')->sort()->values()->all()])
            ->all();
    }

    /** A resposta da capacidade: `can()`, para todos (o SuperAdmin incluído). */
    private function capabilityAnswer(User $user, string $capability): bool
    {
        return $user->can($capability);
    }

    /** @return list<Route> rotas com pelo menos uma guarda por papel */
    private function guardedRoutes(): array
    {
        $router = app('router');

        return array_values(array_filter(
            RouteFacade::getRoutes()->getRoutes(),
            fn (Route $route) => $this->gatesOf($route, $router) !== [],
        ));
    }

    /** @return list<array{0: class-string, 1: list<string>}> */
    private function gatesOf(Route $route, $router = null): array
    {
        $router ??= app('router');
        $gates = [];
        foreach ($router->gatherRouteMiddleware($route) as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            [$class, $params] = array_pad(explode(':', $middleware, 2), 2, null);
            $params = $params === null ? [] : explode(',', $params);
            // Um `can:` só é guarda de papel quando pede uma capacidade do
            // catálogo (os `can:` de policies sobre um modelo são outra coisa).
            if ($class === Authorize::class && CapabilityCatalogue::describe($params[0] ?? '') === null) {
                continue;
            }
            if (in_array($class, self::ROUTE_GATES, true)) {
                $gates[] = [$class, $params];
            }
        }

        return $gates;
    }

    /** @param list<Route> $routes @return list<string> papel × rota com resposta diferente */
    private function routeMismatches(array $routes): array
    {
        $mismatches = [];

        foreach ($routes as $route) {
            $key = RouteCapabilities::key($route);
            $capability = RouteCapabilities::for($route);

            foreach ($this->users as $role => $user) {
                $today = $this->passesRouteGuardsToday($route, $user);
                $new = in_array($key, RouteCapabilities::OPEN, true)
                    ? $this->passesGlobalGuards($route, $user)
                    : ($capability !== null && $this->capabilityAnswer($user, $capability));

                if ($today !== $new) {
                    $mismatches[] = sprintf('%s × %s: hoje %s, %s %s', $role, $key, $today ? 'entra' : 'recusado', $capability ?? '—', $new ? 'entra' : 'recusado');
                }
            }
        }

        return $mismatches;
    }

    /** @param list<Route> $routes @return list<string> `can:area.verbo` fora do catálogo */
    private function unknownCapabilityCans(array $routes): array
    {
        $unknown = [];
        foreach ($routes as $route) {
            foreach (app('router')->gatherRouteMiddleware($route) as $middleware) {
                if (! is_string($middleware) || ! str_starts_with($middleware, Authorize::class.':')) {
                    continue;
                }
                $ability = explode(',', substr($middleware, strlen(Authorize::class) + 1))[0];
                if (preg_match('/^[a-z_]+\.[a-z_]+$/', $ability) && CapabilityCatalogue::describe($ability) === null) {
                    $unknown[] = RouteCapabilities::key($route).': can:'.$ability;
                }
            }
        }

        return $unknown;
    }

    /** @param list<Route> $routes @return list<string> rotas cujo `can:` não é a linha do MAP */
    private function canMismatches(array $routes): array
    {
        $wrong = [];
        foreach ($routes as $route) {
            foreach ($this->gatesOf($route) as [$class, $params]) {
                if ($class === Authorize::class && $params[0] !== RouteCapabilities::for($route)) {
                    $wrong[] = sprintf('%s: can:%s, MAP %s', RouteCapabilities::key($route), $params[0], RouteCapabilities::for($route) ?? '—');
                }
            }
        }

        return $wrong;
    }

    /** Só para a sonda: troca o `role:` da rota por `can:<capacidade>` neste processo. */
    private function switchToCan(Route $route, string $capability): void
    {
        $middleware = array_values(array_filter(
            (array) $route->getAction('middleware'),
            fn ($m) => ! is_string($m) || (! str_starts_with($m, 'role:') && ! str_starts_with($m, 'can:')),
        ));
        $middleware[] = 'can:'.$capability;

        $route->setAction(array_merge($route->getAction(), ['middleware' => $middleware]));
        $route->computedMiddleware = null;
    }

    /**
     * As guardas de toda a aplicação que dependem do papel: o Inativo é
     * desligado em qualquer rota (EnsureUserIsActive) e o 3D Designer só passa
     * nas rotas de VisualDesignerAccess (RestrictVisualDesigner).
     */
    private function passesGlobalGuards(Route $route, User $user): bool
    {
        if ($user->hasRole('Inactive')) {
            return false;
        }

        return ! VisualDesignerAccess::restricts($user)
            || VisualDesignerAccess::allowsRoute($route, $this->methodOf($route));
    }

    /** Corre as guardas reais da rota com este utilizador. */
    private function passesRouteGuardsToday(Route $route, User $user): bool
    {
        if (! $this->passesGlobalGuards($route, $user)) {
            return false;
        }

        $uri = preg_replace('/\{[^}]+\}/', '1', $route->uri());
        $request = Request::create('/'.ltrim($uri, '/'), $this->methodOf($route));
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession(app('session.store'));
        // O Authorize (`can:`) pergunta ao Gate, que lê o utilizador da guarda.
        Auth::guard()->setUser($user);

        foreach ($this->gatesOf($route) as [$class, $params]) {
            $passed = false;
            try {
                app($class)->handle($request, function () use (&$passed) {
                    $passed = true;

                    return response('ok');
                }, ...$params);
            } catch (HttpExceptionInterface|AuthorizationException) {
                $passed = false;
            }
            if (! $passed) {
                return false;
            }
        }

        return true;
    }

    private function methodOf(Route $route): string
    {
        return collect($route->methods())->reject(fn ($m) => $m === 'HEAD')->first() ?? 'GET';
    }

    /** @return list<string> */
    private static function constant(string $class, string $name): array
    {
        return (new \ReflectionClassConstant($class, $name))->getValue();
    }

    /**
     * As guardas que não são de rota: capacidade => o que o código responde hoje.
     *
     * @return array<string, callable(User): bool>
     */
    private function nonRouteChecks(): array
    {
        $any = fn (array $roles) => fn (User $u) => $u->hasAnyRole($roles);

        return [
            'processos.ver' => fn (User $u) => ProcessManagementAccess::allows($u),
            'processos.ver_todos' => $any(ProcessManagementAccess::SEES_EVERY_PROCESS_ROLES),
            'propostas.rever' => fn (User $u) => ReviewProposalsAccess::allows($u),
            'processos.debug_lembretes' => $any(self::constant(DevReminderDebugController::class, 'ALLOWED_ROLES')),
            'email_processos.usar' => fn (User $u) => ProcessEmailAccess::canUseMailbox($u),
            'email_processos.ver_todos' => $any(ProcessEmailAccess::GLOBAL_ROLES),
            'documentos_identificacao.ver_todos' => $any(IdentityDocumentAccess::TRANSVERSAL_ROLES),
            'imobiliario.gerir' => fn (User $u) => \App\Support\HousingManagementAccess::allows($u),
            'imobiliario.agente_painel' => $any(RealEstateAgentController::VIEWER_ROLES),
            'imobiliario.processos' => fn (User $u) => RealEstateProcessController::canOpen($u),
            'imobiliario.processos_ver_todos' => $any(RealEstateProcess::SEE_ALL_ROLES),
            'imobiliario.processos_fechar' => $any(RealEstateProcess::CLOSE_ROLES),
            'comissoes.ver_financeiro' => fn (User $u) => ComissoesController::canOpenFinancial($u),
            'comissoes.ver_proprias' => fn (User $u) => HomepageNavigationAccess::personalCommissions($u),
            'paineis.equipa' => fn (User $u) => DashboardController::canOpenTeamTab($u, 'team'),
            'paineis.fecho' => $any(DashboardController::FINANCIAL_CLOSE_ROLES),
            'apolices.em_risco' => fn (User $u) => HomepageNavigationAccess::atRiskPolicies($u),
            'apolices.em_risco_ver_todas' => $any(AtRiskPolicyService::SEE_ALL_ROLES),
            'clientes.contactos_completos' => $any(ClientContactVisibility::FULL_ACCESS_ROLES),
            'leads.centro' => fn (User $u) => HomepageNavigationAccess::leadCentre($u),
            'leads.ver_todas' => $any(Lead::COMPANY_WIDE_ROLES),
            'leads.distribuir' => $any(self::constant(LeadController::class, 'DISTRIBUTOR_ROLES')),
            'leads.administrar' => $any(self::constant(LeadController::class, 'LEAD_ADMIN_ROLES')),
            // LF-100694: a parte por papel; a condição de equipa é por pessoa
            // (OrganogramaReadAccessTest).
            'organograma.ver' => fn (User $u) => OrganogramaAccess::roleAllows($u),
            'contabilidade.pacote' => fn (User $u) => \App\Support\AccountingAccess::allows($u),
            'organograma.mudar_supervisor' => $any(self::constant(OrganogramaController::class, 'EDIT_ROLES')),
            'staff.ver' => $any(StaffManagementAccess::ROLES),
            'staff.registar' => fn (User $u) => StaffManagementAccess::canRegister($u),
            'tickets.gerir' => $any(SupportTicket::MANAGER_ROLES),
            'pos_formacao.administrar' => $any(self::constant(PostTrainingFollowupController::class, 'ADMIN_ROLES')),
            'academia.formador' => $any(AcademyTraineeFormacaoController::REPLY_ROLES),
            // LF-100495 (auditoria #13 #41 #42): quem passa por cima do âmbito do formador.
            'academia.gerir' => $any(AcademyRecordScope::MANAGER_ROLES),
            'mida.usar' => fn (User $u) => MidaAccess::allowsUser($u),
            'mida.modo_deus' => $any(MidaAccess::GOD_MODE_ROLES),
            'mida.reunioes' => fn (User $u) => app(MidaMeetingPolicy::class)->viewAny($u)->allowed(),
            'marketing.estudio' => fn (User $u) => \App\Support\MarketingStudioAccess::allows($u),
            'mida.reunioes_financeiro' => fn (User $u) => app(MidaMeetingFinancePolicy::class)->viewAny($u)->allowed(),
        ];
    }

    /** @return array<string, list<string>> função => allowedRoles */
    private function permissionsJsLists(): array
    {
        $source = file_get_contents(resource_path('js/Utils/permissions.js'));
        preg_match_all('/export function (\w+)\(user\)\s*\{(.*?)\n\}/s', $source, $functions, PREG_SET_ORDER);

        $lists = [];
        foreach ($functions as [, $name, $body]) {
            if (preg_match('/allowedRoles\s*=\s*\[(.*?)\]/s', $body, $m)) {
                preg_match_all("/'([^']+)'/", $m[1], $roles);
                $lists[$name] = $roles[1];
            }
        }

        return $lists;
    }
}
