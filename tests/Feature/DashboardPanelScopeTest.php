<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Lead;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\RvsSnapshotReceipt;
use App\Models\User;
use App\Services\FeatureUsage\ShortcutService;
use Database\Seeders\BusinessSectorSeeder;
use Database\Seeders\PolicyStatusSeeder;
use Database\Seeders\ProposalStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * LF-100124 (revisão adversarial) — o outro lado do gate.
 *
 * O middleware DashboardAccess deixa TRÊS rotas do grupo /painel/* sem gate de
 * papel — /painel, /painel/leads e /painel/cobrancas — com o argumento de que o
 * payload já vem filtrado pelo utilizador que o pede. Esse argumento é a única
 * coisa que separa "não bloqueado" de "aberto": um painel sem gate e sem âmbito
 * é PIOR do que o furo original, porque ninguém volta a olhar para ele.
 *
 * A matriz do DashboardPanelAccessTest só verifica códigos de estado (200/302,
 * nunca 403) nessas três rotas — nunca verifica que os números que lá chegam são
 * mesmo só os do próprio. Aqui põe-se dados de OUTRA pessoa na base e exige-se
 * que não apareçam, para o Consultor, o Formando e o Agente Imobiliário: os três
 * papéis que o leadsScopeIds()/getTeamMembers() trata como "só os seus".
 *
 * O último teste cobre o utilizador com MAIS DO QUE UM PAPEL (ver LF-100140): o
 * middleware usa hasAnyRole() e aguenta, mas o guardTeamTab() do controlador lia
 * getRoleNames()->first() e mandava embora um CEO que tivesse um segundo papel.
 */
class DashboardPanelScopeTest extends TestCase
{
    use RefreshDatabase;

    /** Os papéis que a aplicação trata como "vê apenas o que é seu". */
    private const SELF_ONLY_ROLES = ['Consultant', 'Trainee', 'RealEstateAgent'];

    private User $outrem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);

        // A pessoa cujos dados NUNCA podem aparecer no painel de mais ninguém.
        $this->outrem = $this->makeUser('Consultant', 'Outrem Alheio');
    }

    private function makeUser(string $role, string $name = 'Teste'): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'is_interno' => true,
            'can_access_insurance' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function makePolicy(User $owner, float $api, string $number): Policy
    {
        $type = InsuranceType::firstWhere('slug', 'vida-teste')
            ?? InsuranceType::forceCreate([
                'name' => 'Vida Teste',
                'slug' => 'vida-teste',
                'rv_code' => 'VT',
                'business_sector_id' => BusinessSector::where('slug', 'insurances')->value('id'),
            ]);

        return Policy::create([
            'number' => $number,
            'start_date' => now()->toDateString(),
            'cancel_date' => null,
            'is_reactivated' => false,
            'base_api' => $api,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id,
            'policy_status_id' => PolicyStatus::firstWhere('slug', 'active')->id,
            'user_id' => $owner->id,
        ]);
    }

    private function makeLead(User $owner, string $name): Lead
    {
        return Lead::create([
            'source' => 'manual',
            'name' => $name,
            'phone' => '912653866',
            'interest' => 'seguro',
            'status' => 'novo',
            'owner_id' => $owner->id,
        ]);
    }

    private function makeReceipt(User $owner, string $policyNumber, float $premium): RvsSnapshotReceipt
    {
        return RvsSnapshotReceipt::create([
            'report' => 'overdue',
            'receipt_number' => $policyNumber . '-1',
            'policy_number' => $policyNumber,
            'owner_user_id' => $owner->id,
            'premium_total' => $premium,
            'days_overdue' => 45,
        ]);
    }

    // ------------------------------------------------------------------
    // /painel — separador Pessoal
    // ------------------------------------------------------------------

    /**
     * O painel pessoal fica sem gate porque lê $user->visiblePolicies(). Prova-se
     * aqui que é mesmo assim: a apólice de outra pessoa não entra no valor de
     * carteira nem na contagem de aprovadas de nenhum dos três papéis.
     */
    public function test_o_painel_pessoal_nao_soma_apolices_de_outrem(): void
    {
        $this->makePolicy($this->outrem, 9999, 'AP-OUTREM');

        foreach (self::SELF_ONLY_ROLES as $role) {
            $user = $this->makeUser($role, "Proprio {$role}");
            $this->makePolicy($user, 111, "AP-{$role}");

            $this->actingAs($user)
                ->get(route('dashboard'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('Dashboard/Index')
                    ->where('resultados.api.current', fn ($v) => (float) $v === 111.0)
                    ->where('resultados.policies.aprovadas', 1)
                    ->where('resultados.viewer_id', $user->id)
                );
        }
    }

    // ------------------------------------------------------------------
    // /painel/leads
    // ------------------------------------------------------------------

    /**
     * O painel de leads fica sem gate porque leadsScopeIds() devolve [$user->id]
     * para estes três papéis. Com uma lead de outra pessoa na base, o funil, os
     * KPIs e a etiqueta de âmbito têm de continuar a falar só do próprio.
     */
    public function test_o_painel_de_leads_so_conta_as_leads_do_proprio(): void
    {
        $this->makeLead($this->outrem, 'Lead da Outra Pessoa');
        $this->makeLead($this->outrem, 'Segunda Lead Alheia');

        // LF-100640: o Formando não conta nenhuma lead real (TraineeRealDataIsolationTest).
        foreach (array_diff(self::SELF_ONLY_ROLES, ['Trainee']) as $role) {
            $user = $this->makeUser($role, "Proprio {$role}");
            $this->makeLead($user, "Lead do {$role}");

            $response = $this->actingAs($user)->get(route('dashboard.leads'));

            $response->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('Dashboard/Index')
                    ->where('resultados.kpis.total', 1)
                    ->where('resultados.kpis.novas', 1)
                    ->where('resultados.scope_label', 'Apenas as tuas leads')
                );

            // Rede de segurança: os nomes alheios não podem sequer estar no
            // HTML (a prop Inertia é serializada para o atributo data-page).
            $response->assertDontSee('Lead da Outra Pessoa', false);
            $response->assertDontSee('Segunda Lead Alheia', false);
        }
    }

    /**
     * E o contrário, para a etiqueta não estar sempre a dizer o mesmo: um CEO vê
     * as leads todas. Sem isto, o teste acima passaria com o funil a zeros.
     */
    public function test_o_painel_de_leads_de_um_ceo_conta_as_leads_de_toda_a_empresa(): void
    {
        $this->makeLead($this->outrem, 'Lead da Outra Pessoa');
        $ceo = $this->makeUser('CEO', 'Chefe');
        $this->makeLead($ceo, 'Lead do CEO');

        $this->actingAs($ceo)
            ->get(route('dashboard.leads'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('resultados.kpis.total', 2)
                ->where('resultados.scope_label', 'Todas as leads da L&F')
            );
    }

    // ------------------------------------------------------------------
    // /painel/cobrancas
    // ------------------------------------------------------------------

    /**
     * O painel de cobranças fica sem gate porque cai no AtRiskPolicyService::
     * scopeFor(), que para quem não é CEO/DiretorFinanceiro devolve
     * getTeamMembers() + o próprio — e para estes três papéis isso é só o
     * próprio. Com recibos de outra pessoa na base, os cartões têm de contar 1.
     */
    public function test_o_painel_de_cobrancas_so_conta_a_carteira_do_proprio(): void
    {
        $this->makeReceipt($this->outrem, 'POL-OUTREM-1', 500);
        $this->makeReceipt($this->outrem, 'POL-OUTREM-2', 500);

        foreach (self::SELF_ONLY_ROLES as $role) {
            $user = $this->makeUser($role, "Proprio {$role}");
            $this->makeReceipt($user, "POL-{$role}", 40);

            $this->actingAs($user)
                ->get(route('dashboard.charges'))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->component('Dashboard/Index')
                    ->where('resultados.cards.overdue.policies', 1)
                    ->where('resultados.cards.overdue.receipts', 1)
                    ->where('resultados.cards.overdue.amount', fn ($v) => (float) $v === 40.0)
                    ->where('resultados.can_sync', false)
                );
        }
    }

    /** O mesmo painel, visto por quem manda: a carteira toda. */
    public function test_o_painel_de_cobrancas_de_um_ceo_conta_a_carteira_de_toda_a_empresa(): void
    {
        $this->makeReceipt($this->outrem, 'POL-OUTREM-1', 500);
        $ceo = $this->makeUser('CEO', 'Chefe');
        $this->makeReceipt($ceo, 'POL-CEO', 60);

        $this->actingAs($ceo)
            ->get(route('dashboard.charges'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('resultados.cards.overdue.policies', 2)
                ->where('resultados.cards.overdue.amount', fn ($v) => (float) $v === 560.0)
            );
    }

    // ------------------------------------------------------------------
    // Utilizador com mais do que um papel (LF-100140)
    // ------------------------------------------------------------------

    /**
     * O middleware decide com hasAnyRole() — resiste a um utilizador com vários
     * papéis. O guardTeamTab() do controlador decidia com
     * getRoleNames()->first(), que colapsa o utilizador ao papel que calhou ser
     * gravado primeiro: um CEO que também fosse Consultor(a) ou Gestor(a) de
     * Crédito passava o middleware e era mandado embora pelo controlador — 302
     * para /painel em vez da página. Duas listas iguais, dois resultados
     * diferentes; era essa a "segunda verdade" que faltava fechar.
     *
     * O papel extra é atribuído PRIMEIRO de propósito, que é o caso mau.
     */
    public function test_um_ceo_com_um_segundo_papel_nao_perde_os_separadores_de_estrutura(): void
    {
        // Merge com main: a ordem de getRoleNames() segue o id do papel, e o
        // CreditTeamManager tem id maior do que o CEO — para ele o CEO sai
        // primeiro e o caso mau não se forma. A sanidade passa a ser: pelo
        // menos UM dos papéis extra forma o caso mau (o Consultant forma).
        $badCases = 0;

        foreach (['Consultant', 'CreditTeamManager'] as $extra) {
            $ceo = User::factory()->create([
                'name' => "CEO com {$extra}",
                'is_interno' => true,
                'can_access_insurance' => true,
            ]);
            $ceo->assignRole($extra);
            $ceo->assignRole('CEO');
            $ceo->refresh();

            // Sanidade: o papel colapsado NÃO é o CEO — é isto que fazia o bug.
            if ($ceo->getRoleNames()->first() === $extra) {
                $badCases++;
            }

            foreach (['dashboard.team', 'dashboard.ddjs', 'dashboard.des', 'dashboard.cs'] as $route) {
                $this->assertSame(
                    200,
                    $this->actingAs($ceo)->get(route($route))->getStatusCode(),
                    "Um CEO que também é {$extra} devia ver {$route}."
                );
            }
        }

        $this->assertGreaterThanOrEqual(1, $badCases, 'nenhum papel extra ficou à frente do CEO: o teste não mede o bug');
    }

    // ------------------------------------------------------------------
    // Becos sem saída: o gate fecha portas que a aplicação continua a oferecer
    // ------------------------------------------------------------------

    /**
     * O quadro "Navegar por objetivo" é construído a partir das visitas dos
     * últimos 90 DIAS, e o FeatureCatalog documenta a invariante "o quadro nunca
     * guarda uma funcionalidade que o utilizador não consiga abrir, porque lá
     * chegou com um 2xx". O gate deste PR torna essa frase falsa
     * retroativamente: antes dele, /painel/carteiras dava 200 a toda a gente,
     * portanto há visitas gravadas por quem agora leva 403 — e o cartão
     * "Carteiras" continuaria a aparecer-lhes durante três meses.
     */
    public function test_o_quadro_de_atalhos_nao_oferece_um_painel_que_agora_recusa(): void
    {
        $consultor = $this->makeUser('Consultant', 'Com historico');
        DB::table('feature_visits')->insert([
            'user_id' => $consultor->id,
            'feature_key' => 'wallets',
            'day' => now()->subDays(3)->toDateString(),
            'visits' => 9,
        ]);

        // A visita está mesmo lá — sem isto o teste passava por vacuidade.
        $this->assertSame(1, DB::table('feature_visits')->where('user_id', $consultor->id)->count());

        $this->assertNotContains('wallets', app(ShortcutService::class)->topKeys($consultor->fresh()));

        // E o cartão não chega ao browser em prop nenhuma.
        $this->actingAs($consultor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('objectiveShortcuts', fn ($keys) => ! in_array('wallets', (array) $keys, true))
            );
    }

    /** E a quem o pode abrir, o atalho mantém-se. */
    public function test_o_quadro_de_atalhos_mantem_o_painel_para_quem_o_pode_abrir(): void
    {
        $fd = $this->makeUser('FinancialDirector', 'Direcao Financeira');
        DB::table('feature_visits')->insert([
            'user_id' => $fd->id,
            'feature_key' => 'wallets',
            'day' => now()->subDays(3)->toDateString(),
            'visits' => 9,
        ]);

        $this->assertContains('wallets', app(ShortcutService::class)->topKeys($fd->fresh()));
    }

    /**
     * Dentro do próprio painel de crédito, os cartões de topo navegavam para
     * /painel/producao — cuja audiência (CEO, SuperAdmin, Diretor(a)
     * Financeiro, Coordenador(a)) não inclui o Super Gestor(a) de Crédito, que é
     * quem o painel serve. Era um 403 a partir de uma página autorizada.
     */
    public function test_o_painel_de_credito_nao_oferece_producao_a_quem_leva_403_nela(): void
    {
        $gestor = $this->makeUser('CreditManager', 'Super Gestor');

        $this->actingAs($gestor)
            ->get(route('dashboard.credit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('resultados.can_open_production', false)
            );

        // E o destino é mesmo recusado — a prop não está a mentir.
        $this->actingAs($gestor)->get(route('dashboard.production'))->assertStatus(403);

        $ceo = $this->makeUser('CEO', 'Chefe');
        $this->actingAs($ceo)
            ->get(route('dashboard.credit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('resultados.can_open_production', true)
            );
    }

    /** O componente tem mesmo de consultar a prop antes de navegar. */
    public function test_o_componente_do_painel_de_credito_consulta_a_prop_antes_de_navegar(): void
    {
        $jsx = file_get_contents(resource_path('js/Components/Dashboard/CreditPanel.jsx'));

        $this->assertStringContainsString('can_open_production', $jsx);
        $this->assertMatchesRegularExpression(
            '/if \(!canOpenProduction\) return;\s*\n\s*router\.visit\(route\("dashboard\.production"\)\);/',
            $jsx
        );
    }

    /**
     * O simétrico: acumular papéis não pode ABRIR um painel. Um Consultor que
     * também seja Formando(a) continua fora dos painéis de toda a empresa.
     */
    public function test_acumular_papeis_de_base_nao_abre_nenhum_painel_da_empresa(): void
    {
        $user = User::factory()->create(['is_interno' => true, 'can_access_insurance' => true]);
        $user->assignRole('Consultant');
        $user->assignRole('Trainee');

        foreach (['dashboard.production', 'dashboard.wallets', 'dashboard.total', 'dashboard.payments', 'dashboard.credit', 'dashboard.team'] as $route) {
            $this->assertPanelRefuses($user, $route);
        }
    }

    /**
     * A recusa com a cara que o gate dá a esta rota (merge com main): 403 por
     * omissão; redirect para /painel nos separadores de estrutura
     * (DashboardAccess::REDIRECT_HOME_EVERYONE_ELSE). Nos dois casos o
     * controlador não corre — nenhum dos dois é uma página.
     */
    private function assertPanelRefuses(User $user, string $route): void
    {
        $response = $this->actingAs($user)->get(route($route));

        if (in_array($route, \App\Http\Middleware\DashboardAccess::REDIRECT_HOME_EVERYONE_ELSE, true)) {
            $response->assertRedirect(route('dashboard'));

            return;
        }

        $response->assertStatus(403);
    }

    // ------------------------------------------------------------------
    // Homepage cards (Ricardo's validation, 11/09)
    // ------------------------------------------------------------------

    /**
     * The homepage of Coordinator, NationalCoordinator and OperationsDirector
     * (ResponsibilitiesContainer), and SuperAdmin's (the CEO page), draws
     * "Dashboard Administrativa", "Contratos", "Dashboard Comercial" and the
     * credit "Dashboard" to every role. After the gate those cards led to
     * "Acesso Negado". The homepage now shares which gated panels the user
     * cannot open, and every panel listed must really answer 403.
     */
    public function test_a_homepage_lista_os_paineis_que_cada_papel_nao_pode_abrir(): void
    {
        $cases = [
            'Coordinator' => [
                'denied' => ['dashboard.analyse', 'dashboard.contracts', 'dashboard.team', 'dashboard.credit'],
                'allowed' => ['dashboard.ddjs', 'dashboard.wallets', 'dashboard.production'],
            ],
            // LF-1380 — o dashboard próprio abre Análise, Crédito e Produção;
            // Contratos e Equipa continuam fora.
            'OperationsDirector' => [
                'denied' => ['dashboard.contracts', 'dashboard.team'],
                'allowed' => ['dashboard.analyse', 'dashboard.credit', 'dashboard.production'],
            ],
            'SuperAdmin' => [
                'denied' => ['dashboard.team'],
                'allowed' => ['dashboard.analyse', 'dashboard.contracts', 'dashboard.credit'],
            ],
            'CEO' => [
                'denied' => [],
                'allowed' => ['dashboard.analyse', 'dashboard.contracts', 'dashboard.team', 'dashboard.credit'],
            ],
        ];

        foreach ($cases as $role => $case) {
            $user = $this->makeUser($role, "Homepage {$role}");
            $denied = null;

            $this->actingAs($user)
                ->get(route('homepage'))
                ->assertOk()
                ->assertInertia(function (AssertableInertia $page) use (&$denied) {
                    $page->where('deniedDashboardPanels', function ($value) use (&$denied) {
                        $denied = collect($value)->values()->all();

                        return true;
                    });
                });

            foreach ($case['denied'] as $route) {
                $this->assertContains($route, $denied, "{$role}: {$route} devia estar em deniedDashboardPanels.");
            }
            foreach ($case['allowed'] as $route) {
                $this->assertNotContains($route, $denied, "{$role}: {$route} não devia estar em deniedDashboardPanels.");
            }
            if ($role === 'CEO') {
                $this->assertSame([], $denied);
            }

            // The prop must not lie: every panel it hides really refuses.
            foreach ($denied as $route) {
                $this->assertPanelRefuses($user, $route);
            }
        }
    }

    /** Only the homepage draws those cards, so no other page pays for the prop. */
    /**
     * LF-1795: a prop vai também para as rotas do painel (o CEODashboard, que
     * serve o CEO e o SuperAdmin, esconde os separadores recusados), e continua
     * a não ir para o resto da plataforma.
     */
    public function test_a_prop_de_paineis_recusados_so_existe_na_homepage_e_no_painel(): void
    {
        $consultor = $this->makeUser('Consultant', 'Fora da homepage');

        $this->actingAs($consultor)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('deniedDashboardPanels', fn ($denied) => in_array('dashboard.payments', collect($denied)->all(), true))
            );

        $this->actingAs($consultor)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('deniedDashboardPanels', null)
            );
    }

    /** Both cards must actually read the prop before drawing themselves. */
    public function test_os_cartoes_da_homepage_consultam_a_prop_antes_de_se_desenharem(): void
    {
        $dashboard = file_get_contents(resource_path('js/Components/Homepage/ResponsibilityCards/Dashboard.jsx'));
        $this->assertMatchesRegularExpression(
            '/if \(props\.specificRoute && deniedPanels\.includes\(props\.specificRoute\)\) \{\s*return null;/',
            $dashboard
        );

        $contracts = file_get_contents(resource_path('js/Components/Homepage/ResponsibilityCards/Contracts.jsx'));
        $this->assertMatchesRegularExpression(
            '/if \(!props\.onClick && deniedPanels\.includes\("dashboard\.contracts"\)\) \{\s*return null;/',
            $contracts
        );
    }

    /**
     * The "Contratos" manual article (Mida) sends the reader to
     * /painel/contratos, so it may only be served to roles that can open it.
     */
    public function test_o_artigo_contratos_so_e_servido_a_quem_pode_abrir_o_painel(): void
    {
        $this->seed(\Database\Seeders\ManualArticlesSeeder::class);

        $roles = \App\Models\ManualArticle::where('slug', 'contratos')->firstOrFail()->roles->pluck('name')->all();

        $this->assertNotEmpty($roles);
        foreach ($roles as $role) {
            $this->assertContains(
                $role,
                \App\Http\Middleware\DashboardAccess::ROUTE_ROLES['dashboard.contracts'],
                "O artigo «Contratos» é servido a {$role}, que leva 403 em /painel/contratos."
            );
        }
    }
}
