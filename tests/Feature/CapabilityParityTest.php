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
use App\Models\Lead;
use App\Models\RealEstateProcess;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Commissions\GenericCommissionMethods;
use App\Services\Reminders\AtRiskPolicyService;
use App\Services\Reminders\ClientContactVisibility;
use App\Support\Capabilities\CapabilityCatalogue;
use App\Support\Capabilities\RouteCapabilities;
use App\Support\HomepageNavigationAccess;
use App\Support\IdentityDocumentAccess;
use App\Support\MidaAccess;
use App\Support\ProcessEmailAccess;
use App\Support\ProcessManagementAccess;
use App\Support\ReviewProposalsAccess;
use App\Support\VisibilityScope;
use App\Support\VisualDesignerAccess;
use Database\Seeders\CapabilitiesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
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
 * O SuperAdmin compara-se pela matriz (`hasPermissionTo`), não por `can()`: o
 * Gate::before do AppServiceProvider diz «sim» a tudo para ele. Ver
 * test_superadmin_gate_before_would_widen_access.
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
        'realEstateProcesses' => 'imobiliario.processos',
        'commissionsFinancial' => 'comissoes.ver_financeiro',
        'dashboardTeam' => 'paineis.equipa',
        'pdeadsEligible' => 'financeira.pdeads',
        'financialEscriturados' => 'financeira.escriturados',
        'generateCommissions' => 'comissoes.gerar',
        'rvsSync' => 'rvs.sincronizar',
        'paymentsInternal' => 'pagamentos.internos',
        'paymentsConsultant' => 'pagamentos.consultores',
        'processEmail' => 'email_processos.usar',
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
        config(['process_email.enabled' => true, 'services.mida.enabled' => true]);

        foreach ($this->roleNames() as $role) {
            $user = User::factory()->create();
            $user->forceFill(['can_access_insurance' => true])->save();
            $user->assignRole($role);
            $this->users[$role] = $user->fresh();
        }
    }

    // ------------------------------------------------------------ catálogo

    public function test_the_catalogue_has_between_60_and_90_well_formed_capabilities(): void
    {
        $names = CapabilityCatalogue::names();

        $this->assertGreaterThanOrEqual(60, count($names));
        $this->assertLessThanOrEqual(90, count($names));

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
        $mismatches = [];
        $checked = 0;

        foreach ($this->guardedRoutes() as $route) {
            $key = RouteCapabilities::key($route);
            $capability = RouteCapabilities::for($route);

            foreach ($this->users as $role => $user) {
                $today = $this->passesRouteGuardsToday($route, $user);
                $new = in_array($key, RouteCapabilities::OPEN, true)
                    ? $this->passesGlobalGuards($route, $user)
                    : ($capability !== null && $this->capabilityAnswer($user, $capability));
                $checked++;

                if ($today !== $new) {
                    $mismatches[] = sprintf('%s × %s: hoje %s, %s %s', $role, $key, $today ? 'entra' : 'recusado', $capability ?? '—', $new ? 'entra' : 'recusado');
                }
            }
        }

        $this->assertGreaterThan(4000, $checked);
        $this->assertSame([], $mismatches, "Papel × rota com resposta diferente:\n".implode("\n", $mismatches));
    }

    /**
     * Fixa um facto que os PRs de área têm de resolver ANTES de trocar
     * `role:` por `can:`: o Gate::before do AppServiceProvider faz `can()`
     * devolver true ao SuperAdmin para tudo, incluindo rotas que hoje lhe são
     * recusadas (comissões, processos, painel da equipa…). Quando o Gate::before
     * for restringido, este teste falha e sai.
     */
    public function test_superadmin_gate_before_would_widen_access(): void
    {
        $superAdmin = $this->users['SuperAdmin'];
        $widened = [];

        foreach ($this->guardedRoutes() as $route) {
            $capability = RouteCapabilities::for($route);
            if ($capability === null) {
                continue;
            }
            if ($superAdmin->can($capability) && ! $this->passesRouteGuardsToday($route, $superAdmin)) {
                $widened[$capability] = true;
            }
        }

        $this->assertNotEmpty($widened);
        $this->assertTrue($superAdmin->can('comissoes.gerar'));
        $this->assertFalse($superAdmin->hasPermissionTo('comissoes.gerar'));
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
            $this->assertSame(VisibilityScope::for($user), $role->visibility_scope, "{$roleName}.visibility_scope");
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

    /** A resposta da capacidade; o SuperAdmin pela matriz (Gate::before diz sempre sim). */
    private function capabilityAnswer(User $user, string $capability): bool
    {
        return $user->hasRole('SuperAdmin')
            ? $user->hasPermissionTo($capability)
            : $user->can($capability);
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
            if (in_array($class, self::ROUTE_GATES, true)) {
                $gates[] = [$class, $params === null ? [] : explode(',', $params)];
            }
        }

        return $gates;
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

        foreach ($this->gatesOf($route) as [$class, $params]) {
            $passed = false;
            try {
                app($class)->handle($request, function () use (&$passed) {
                    $passed = true;

                    return response('ok');
                }, ...$params);
            } catch (HttpExceptionInterface) {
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
            'organograma.mudar_supervisor' => $any(self::constant(OrganogramaController::class, 'EDIT_ROLES')),
            'staff.ver' => $any(StaffManagementAccess::ROLES),
            'staff.registar' => fn (User $u) => StaffManagementAccess::canRegister($u),
            'tickets.gerir' => $any(SupportTicket::MANAGER_ROLES),
            'pos_formacao.administrar' => $any(self::constant(PostTrainingFollowupController::class, 'ADMIN_ROLES')),
            'academia.formador' => $any(AcademyTraineeFormacaoController::REPLY_ROLES),
            'mida.usar' => fn (User $u) => MidaAccess::allowsUser($u),
            'mida.modo_deus' => $any(MidaAccess::GOD_MODE_ROLES),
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
