<?php

namespace Tests\Feature\Home;

use App\Http\Controllers\DashboardController;
use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\GeneralSetting;
use App\Models\InsuranceType;
use App\Models\Lead;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\RvsSync;
use App\Models\User;
use App\Services\Home\CeoHomeData;
use App\Services\NeedsYou\Providers\UsersWithoutSupervisorProvider;
use App\Services\NeedsYou\Support\CreditSide;
use App\Support\Features;
use App\Support\ProcessManagementAccess;
use Carbon\Carbon;
use Database\Seeders\PolicyStatusSeeder;
use Database\Seeders\ProposalStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-1687 — a página inicial 2.0 do CEO (spec §7). Cada número é comparado
 * com o painel de hoje para onde o bloco leva; cada bloco tem um utilizador
 * que NÃO o deve receber; com as flags desligadas nada muda para ninguém.
 */
class CeoHomeTest extends TestCase
{
    use RefreshDatabase;

    /** As props de hoje (Homepage/CEO), que a flag desligada tem de manter. */
    private const TODAYS_PROPS = ['userRole', 'homepageWelcomeSection', 'homepageNewsSection', 'birthdaysToday', 'atRiskPolicies', 'devPopupSim'];

    private int $activeStatusId;

    private int $cancelledStatusId;

    private int $insuranceTypeId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);
        $this->activeStatusId = (int) PolicyStatus::where('slug', 'active')->value('id');
        $this->cancelledStatusId = (int) PolicyStatus::where('slug', 'cancelled')->value('id');
        $this->insuranceTypeId = (int) (InsuranceType::query()->where('slug', 'home-life')->first()
            ?? InsuranceType::forceCreate(['business_sector_id' => 1, 'name' => 'Seguro de Vida Habitação', 'slug' => 'home-life', 'rv_code' => 'T-HL']))->id;

        config([
            'features.home_v2_ceo' => true,
            'features.platform_v2_shell' => true,
            'features.needs_you' => true,
        ]);
        CreditSide::forgetMemo();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ helpers

    private function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['email_verified_at' => now(), 'can_access_insurance' => true], $attributes));
        $user->assignRole($role);

        return $user->fresh();
    }

    /** A definição «Quem vê a Mida» (MidaAccess::visibleRoles) tal como a página de Definições a grava. */
    private function midaVisibleTo(array $roles): void
    {
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => json_encode($roles), 'type' => 'json']);
    }

    private function policy(array $attributes = []): Policy
    {
        return Policy::create(array_merge([
            'number' => '07/' . random_int(100000, 999999),
            'start_date' => now()->toDateString(),
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->insuranceTypeId,
            'policy_status_id' => $this->activeStatusId,
        ], $attributes));
    }

    private function funding(array $attributes = []): Funding
    {
        return Funding::create(array_merge([
            'number' => 'F-' . random_int(100000, 999999),
            'deed_date' => now()->toDateString(),
            'deed_amount' => 100000,
        ], $attributes));
    }

    /** @return array<string, mixed> a prop `ceoHome` da página Home2/Ceo */
    private function ceoHome(User $user): array
    {
        $props = [];
        $this->actingAs($user)->get(route('homepage'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $page->component('Home2/Ceo');
                $props = $page->toArray()['props'];
            });

        $this->assertArrayHasKey('ceoHome', $props);

        return $props['ceoHome'];
    }

    /** @return array<string, mixed>|null o grupo do motor com esta chave */
    private function needsYouGroup(array $home, string $key): ?array
    {
        foreach ($home['needsYou']['groups'] ?? [] as $group) {
            if ($group['key'] === $key) {
                return $group;
            }
        }

        return null;
    }

    private function countQueries(callable $run): int
    {
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        $run();

        return $n;
    }

    // ------------------------------------------------------------------ §7.1 / §7.2 — flags e papéis

    public function test_the_flag_is_off_by_default_and_shared(): void
    {
        config(['features.home_v2_ceo' => false]);
        $this->assertFalse(Features::homeV2Ceo());

        $this->actingAs($this->user('CEO'))->get(route('homepage'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('features.homeV2Ceo', false));

        config(['features.home_v2_ceo' => true]);
        $this->assertTrue(Features::homeV2Ceo());
    }

    public function test_flag_off_renders_todays_ceo_homepage(): void
    {
        config(['features.home_v2_ceo' => false]);
        $ceo = $this->user('CEO');

        $this->actingAs($ceo)->get(route('homepage'))
            ->assertOk()
            ->assertInertia(function (Assert $page) {
                $page->component('Homepage/CEO')->missing('ceoHome');
                foreach (self::TODAYS_PROPS as $prop) {
                    $page->has($prop);
                }
            });
    }

    public function test_the_home_flag_alone_does_nothing_without_the_shell(): void
    {
        // Q3 a): é a banda 2.0 que dá o «Bom dia»; sem ela a página 2.0 não
        // tem saudação nenhuma, por isso não se liga.
        config(['features.platform_v2_shell' => false]);

        $this->actingAs($this->user('CEO'))->get(route('homepage'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Homepage/CEO')->missing('ceoHome'));
    }

    public function test_only_the_ceo_page_role_gets_the_payload(): void
    {
        foreach (['Consultant', 'TeamDirector', 'NationalCoordinator', 'FinancialDirector'] as $role) {
            $this->actingAs($this->user($role))->get(route('homepage'))
                ->assertOk()
                ->assertInertia(function (Assert $page) use ($role) {
                    $component = $page->toArray()['component'];
                    $this->assertNotSame('Home2/Ceo', $component, "{$role} recebeu a página do CEO");
                    $page->missing('ceoHome');
                });
        }

        // O SuperAdmin usa a página do CEO (homepageRole), com os blocos que a matriz dele abre.
        $home = $this->ceoHome($this->user('SuperAdmin'));
        $this->assertNotNull($home['premiums']);
        $this->assertNotNull($home['credit']);
        $this->assertNotNull($home['wallet']);
    }

    // ------------------------------------------------------------------ §7.3 — prémios

    public function test_premiums_follow_the_production_definition(): void
    {
        $ceo = $this->user('CEO');
        $seller = $this->user('Consultant');

        $this->policy(['user_id' => $seller->id, 'base_api' => 100, 'complementary_api' => 20]);
        // Cancelada por data (estado ainda «active»): a produção não a conta.
        $this->policy(['user_id' => $seller->id, 'base_api' => 500, 'cancel_date' => now()->toDateString()]);
        // Estado cancelado: também não.
        $this->policy(['user_id' => $seller->id, 'base_api' => 300, 'policy_status_id' => $this->cancelledStatusId]);
        // Ano passado: fora do YTD.
        $this->policy(['user_id' => $seller->id, 'base_api' => 1000, 'start_date' => now()->subYear()->toDateString()]);

        $home = $this->ceoHome($ceo);
        $this->assertSame(120.0, (float) $home['premiums']['ytd']);
        $this->assertSame(120.0, (float) $home['premiums']['month']);
        $this->assertSame(route('dashboard.production'), $home['premiums']['url']);
        $this->assertCount(CeoHomeData::MONTHS, $home['premiums']['months']);
        $this->assertSame(120.0, (float) end($home['premiums']['months'])['value']);

        // O MESMO número que o separador Produção do CEO para este ano.
        $yearly = null;
        $this->actingAs($ceo)->get(route('dashboard.production'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$yearly) {
                $yearly = $page->toArray()['props']['resultados']['production']['insurance']['yearly'];
            });
        $this->assertSame((float) $home['premiums']['ytd'], (float) array_sum($yearly));
    }

    // ------------------------------------------------------------------ §7.4 — crédito

    public function test_credit_is_the_12_month_rolling_window(): void
    {
        $ceo = $this->user('CEO');
        $start = DashboardController::fundingTargetWindowStart();

        $this->funding(['deed_amount' => 1000, 'deed_date' => $start->copy()->subDay()->toDateString()]); // fora
        $this->funding(['deed_amount' => 2000, 'deed_date' => $start->toDateString()]);                    // dentro
        $this->funding(['deed_amount' => 3000, 'deed_date' => now()->toDateString()]);                      // dentro

        $home = $this->ceoHome($ceo);
        $this->assertSame(5000.0, (float) $home['credit']['rolling12']);
        $this->assertSame(3000.0, (float) $home['credit']['month']);
        $this->assertSame(route('dashboard.credit'), $home['credit']['url']);
        $this->assertGreaterThan(0, $home['credit']['target']);
    }

    // ------------------------------------------------------------------ §7.5 — carteira e cobranças

    public function test_wallet_count_and_overdue_match_the_wallets_and_charges_tabs(): void
    {
        $ceo = $this->user('CEO');
        $seller = $this->user('Consultant');
        $this->policy(['user_id' => $seller->id, 'number' => 'A-1']);
        $this->policy(['user_id' => $seller->id, 'number' => 'A-2']);
        $this->policy(['user_id' => $seller->id, 'number' => 'A-3', 'cancel_date' => now()->toDateString()]);

        // Sem sincronização Real Vida: a linha «em atraso» não existe (§6).
        $home = $this->ceoHome($ceo);
        $this->assertSame(2, $home['wallet']['policies']);
        $this->assertNull($home['wallet']['overdue']);
        $this->assertSame(route('dashboard.wallets', ['mode' => 'god']), $home['wallet']['url']);

        // Dois recibos da mesma apólice em atraso + um de outra = 2 apólices.
        $sync = RvsSync::create(['year' => now()->year, 'month' => now()->month]);
        foreach ([['A-1', 10], ['A-1', 40], ['A-2', 5]] as [$number, $days]) {
            DB::table('rvs_snapshot_receipts')->insert([
                'rvs_sync_id' => $sync->id,
                'report' => 'overdue',
                'policy_number' => $number,
                'owner_user_id' => $seller->id,
                'days_overdue' => $days,
                'premium_total' => 10,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $home = $this->ceoHome($ceo);
        $this->assertSame(2, $home['wallet']['overdue']['policies']);
        $this->assertSame(route('reminders.at-risk'), $home['wallet']['overdue']['url']);

        $charges = null;
        $this->actingAs($ceo)->get(route('dashboard.charges'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$charges) {
                $charges = $page->toArray()['props']['resultados']['cards']['overdue']['policies'];
            });
        $this->assertSame($charges, $home['wallet']['overdue']['policies']);

        // Sem acesso a seguros a linha não aparece (charges() responde 404 a essa conta).
        $home = $this->ceoHome($this->user('CEO', ['can_access_insurance' => false]));
        $this->assertNull($home['wallet']['overdue']);
    }

    // ------------------------------------------------------------------ §7.6 — 6 meses atravessam o ano

    public function test_six_month_chart_spans_the_year_boundary(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-02-10 10:00:00', 'Europe/Lisbon'));
        $ceo = $this->user('CEO');
        $seller = $this->user('Consultant');

        foreach (['2026-08-20' => 1, '2026-09-05' => 10, '2026-12-31' => 20, '2027-01-03' => 30, '2027-02-04' => 40, '2027-02-20' => 50] as $date => $api) {
            $this->policy(['user_id' => $seller->id, 'start_date' => $date, 'base_api' => $api]);
        }
        // Q2 a): 1–10 de fevereiro (40) vs 1–10 de janeiro (30) = +33 %.

        $home = $this->ceoHome($ceo);
        $months = $home['premiums']['months'];
        $this->assertSame(['Set', 'Out', 'Nov', 'Dez', 'Jan', 'Fev'], array_column($months, 'label'));
        $this->assertSame(['2026-09', '2026-10', '2026-11', '2026-12', '2027-01', '2027-02'], array_column($months, 'key'));
        $this->assertSame([10.0, 0.0, 0.0, 20.0, 30.0, 40.0], array_map('floatval', array_column($months, 'value')), 'agosto fora, 20/02 ainda não aconteceu');
        $this->assertSame(40.0, (float) $home['premiums']['month']);
        $this->assertSame(30.0, (float) $home['premiums']['previousSameDays']);
        $this->assertSame(33, $home['premiums']['deltaPct']);
        $this->assertSame('janeiro', $home['premiums']['previousMonthName']);
        $this->assertSame('fevereiro', $home['monthName']);
    }

    public function test_delta_has_no_base_when_the_previous_month_had_nothing(): void
    {
        $this->assertNull(CeoHomeData::deltaPct(100, 0));
        $this->assertSame(-50, CeoHomeData::deltaPct(50, 100));
        $this->assertSame(12, CeoHomeData::deltaPct(112, 100));
    }

    // ------------------------------------------------------------------ §7.7 — processos sem gestora

    public function test_unassigned_provider_matches_the_triage_queue(): void
    {
        $ceo = $this->user('CEO');
        $gc = $this->user('CreditTeamManager');
        foreach (['Novo', 'RGPD enviado', 'Documentos em validação'] as $stage) {
            Proposal::factory()->credit()->create(['credit_manager_id' => null, 'stage' => $stage]);
        }
        Proposal::factory()->credit()->create(['credit_manager_id' => null, 'stage' => 'Cancelado']);
        Proposal::factory()->credit()->create(['credit_manager_id' => $gc->id, 'stage' => 'Novo']);

        $home = $this->ceoHome($ceo);
        $group = $this->needsYouGroup($home, 'credit_without_gc');
        $this->assertNotNull($group);
        $this->assertSame(3, $group['count']);
        $this->assertSame(ProcessManagementAccess::unassignedQuery($ceo)->count(), $group['count']);
        $this->assertSame(route('process.credit-manager.unassigned'), $group['items'][0]['url']);
        $this->assertSame('Distribuir', $group['items'][0]['actionLabel']);
    }

    // ------------------------------------------------------------------ §7.8 — escrituras por marcar

    public function test_deeds_to_register_matches_the_escriturados_queue(): void
    {
        $ceo = $this->user('CEO');

        Proposal::factory()->credit()->create(['stage' => 'Escriturado']);
        Proposal::factory()->credit()->create(['stage' => 'Escriturado']);
        $registered = Proposal::factory()->credit()->create(['stage' => 'Escriturado']);
        $this->funding(['proposal_id' => $registered->id]);
        Proposal::factory()->credit()->create(['stage' => 'Escrituras Agendada']); // ainda não escriturado: fora

        // Decisão 17/11: a fila das escrituras, sem o stepper do fecho (fora da v1 do CEO).
        $home = $this->ceoHome($ceo);
        $group = $this->needsYouGroup($home, 'deeds_to_register');
        $this->assertNotNull($group);
        $this->assertSame(2, $group['count']);
        $this->assertSame('2 escrituras por marcar', $group['items'][0]['title']);
        $this->assertSame('Rever', $group['items'][0]['actionLabel']);
        $this->assertSame(route('financial.escriturados'), $group['items'][0]['url']);
        $this->assertNull($this->needsYouGroup($home, 'commission_close_step'), 'o stepper do fecho fica fora da home do CEO');
    }

    // ------------------------------------------------------------------ §7.9 — leads sem dono

    public function test_leads_unowned_24h_excludes_fresh_owned_and_closed(): void
    {
        $ceo = $this->user('CEO');
        $owner = $this->user('Consultant');
        $mk = function (array $columns, int $hoursAgo): void {
            $lead = Lead::create(['name' => 'Lead', 'status' => 'novo', 'source' => 'manual']);
            DB::table('leads')->where('id', $lead->id)->update(array_merge(['created_at' => now()->subHours($hoursAgo), 'resgatada_at' => null], $columns));
        };
        $mk([], 25);                                   // dentro
        $mk([], 2);                                    // fresca: fora
        $mk(['owner_id' => $owner->id], 30);           // com dono: fora
        $mk(['status' => 'ganho'], 30);                // fechada: fora

        $home = $this->ceoHome($ceo);
        $group = $this->needsYouGroup($home, 'leads_unowned_24h');
        $this->assertNotNull($group);
        $this->assertSame(1, $group['count']);
        $this->assertStringStartsWith(route('leads.index'), $group['items'][0]['url']);
    }

    // ------------------------------------------------------------------ §7.10 — pessoas sem supervisor

    public function test_people_without_supervisor_has_parity_with_the_organograma(): void
    {
        $ceo = $this->user('CEO');
        $td = $this->user('TeamDirector', ['supervisor_id' => $ceo->id]);
        $this->user('Consultant', ['supervisor_id' => $td->id]);
        $this->user('Consultant');
        $this->user('Consultant');
        $gone = $this->user('Inactive');
        $this->user('Consultant', ['supervisor_id' => $gone->id]);

        $method = new \ReflectionMethod(\App\Http\Controllers\OrganogramaController::class, 'buildTree');
        $method->setAccessible(true);
        $unlinked = count($method->invoke(app(\App\Http\Controllers\OrganogramaController::class))['unlinked']);

        $home = $this->ceoHome($ceo);
        $group = $this->needsYouGroup($home, 'users_without_supervisor');
        $this->assertNotNull($group);
        $this->assertSame($unlinked, $group['count']);
        $this->assertSame(UsersWithoutSupervisorProvider::count(), $group['count']);
        $this->assertSame(route('organograma.index'), $group['items'][0]['url']);
    }

    // ------------------------------------------------------------------ §7.11 — SuperAdmin

    public function test_superadmin_sees_only_rows_his_matrix_grants(): void
    {
        $prev = now()->startOfMonth()->subMonth();
        RvsSync::create(['year' => $prev->year, 'month' => $prev->month]);
        Proposal::factory()->credit()->create(['credit_manager_id' => null, 'stage' => 'Novo']);
        Proposal::factory()->credit()->create(['stage' => 'Escriturado']);
        $this->user('Consultant'); // sem supervisor
        $lead = Lead::create(['name' => 'Velha', 'status' => 'novo', 'source' => 'manual']);
        DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subHours(30)]);

        $ceo = $this->ceoHome($this->user('CEO'));
        $this->assertSame(
            CeoHomeData::NEEDS_YOU_KEYS,
            array_column($ceo['needsYou']['groups'], 'key'),
            'âncora: com dados, o CEO tem as 4 linhas, PELA ORDEM do spec (C1 §3), não pela prioridade do motor'
        );

        $sa = $this->ceoHome($this->user('SuperAdmin'));
        foreach (['credit_without_gc', 'deeds_to_register', 'users_without_supervisor', 'leads_unowned_24h', 'commission_close_step'] as $key) {
            $this->assertNull($this->needsYouGroup($sa, $key), "SuperAdmin não tem a guarda de {$key}");
        }
    }

    public function test_superadmin_who_is_also_coordinator_sees_premiums_like_his_production_tab(): void
    {
        // Vitor (revisão do #1442, 20/11): um SuperAdmin com um papel de coordenação
        // abre a home do CEO (primeiro papel → homepageRole CEO), mas a Produção dele
        // passa por ProductionScope e tira a produção pessoal do CEO. A home somava-a.
        $ceo = $this->user('CEO');
        $seller = $this->user('Consultant');
        $this->policy(['user_id' => $seller->id, 'base_api' => 100]);
        $this->policy(['user_id' => $ceo->id, 'base_api' => 1000]);

        $sa = $this->user('SuperAdmin');
        $sa->assignRole('Coordinator');
        $sa = $sa->fresh();
        $this->assertTrue(\App\Support\ProductionScope::appliesTo($sa), 'âncora: a regra dos coordenadores aplica-se-lhe');

        $home = $this->ceoHome($sa);
        $this->assertTrue($home['can']['production'], 'âncora: o bloco de prémios abre-se-lhe');
        $this->assertSame(100.0, (float) $home['premiums']['ytd'], 'sem a produção pessoal do CEO');
        if ($home['wallet'] !== null) { // só se a matriz lhe abrir o bloco das carteiras
            $this->assertSame(1, (int) $home['wallet']['policies'], 'a carteira idem');
        }

        $yearly = null;
        $this->actingAs($sa)->get(route('dashboard.production'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$yearly) {
                $yearly = $page->toArray()['props']['resultados']['production']['insurance']['yearly'];
            });
        $this->assertSame((float) $home['premiums']['ytd'], (float) array_sum($yearly), 'o mesmo número que o separador Produção dele');

        // O CEO continua a ver a empresa toda (a regra é inerte para ele).
        $this->assertSame(1100.0, (float) $this->ceoHome($ceo)['premiums']['ytd']);
    }

    public function test_superadmin_overdue_line_is_scoped_like_the_at_risk_page(): void
    {
        $seller = $this->user('Consultant');
        $this->policy(['user_id' => $seller->id, 'number' => 'A-1']);
        $sync = RvsSync::create(['year' => now()->year, 'month' => now()->month]);
        DB::table('rvs_snapshot_receipts')->insert([
            'rvs_sync_id' => $sync->id, 'report' => 'overdue', 'policy_number' => 'A-1', 'owner_user_id' => $seller->id,
            'days_overdue' => 10, 'premium_total' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // O CEO vê a empresa (scopeFor = 'all').
        $this->assertSame(1, $this->ceoHome($this->user('CEO'))['wallet']['overdue']['policies']);

        // O SuperAdmin passa a guarda (homepageRole CEO + seguros) mas reminders.at-risk
        // recorta-o à sua equipa: o número da home é o da página, não o da empresa.
        $sa = $this->user('SuperAdmin');
        [$scope] = \App\Services\Reminders\AtRiskPolicyService::scopeFor($sa);
        $this->assertIsArray($scope, 'âncora: o SuperAdmin não está em SEE_ALL_ROLES');
        $this->assertTrue($this->ceoHome($sa)['can']['atRisk']);
        $this->assertNull($this->ceoHome($sa)['wallet']['overdue'], 'sem recibos na sua equipa a linha não existe (nunca o 1 da empresa)');

        // O SuperAdmin não tem equipa de ver (User::getTeamMembers: só ele), por isso
        // um recibo de quem o tem como supervisor também não entra — a página
        // reminders.at-risk dele não o mostra. O seu próprio recibo, sim: esse e só esse.
        $below = $this->user('Consultant', ['supervisor_id' => $sa->id]);
        $this->policy(['user_id' => $below->id, 'number' => 'B-1']);
        $this->policy(['user_id' => $sa->id, 'number' => 'S-1']);
        foreach ([['B-1', $below->id], ['S-1', $sa->id]] as [$number, $owner]) {
            DB::table('rvs_snapshot_receipts')->insert([
                'rvs_sync_id' => $sync->id, 'report' => 'overdue', 'policy_number' => $number, 'owner_user_id' => $owner,
                'days_overdue' => 10, 'premium_total' => 10, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->assertSame([$sa->id], \App\Services\Reminders\AtRiskPolicyService::scopeFor($sa->fresh())[0], 'âncora: o recorte da página é só ele');
        $this->assertSame(1, $this->ceoHome($sa->fresh())['wallet']['overdue']['policies']);
        $this->assertSame(3, $this->ceoHome($this->user('CEO'))['wallet']['overdue']['policies']);
    }

    public function test_wallet_block_needs_the_company_wide_wallet_value(): void
    {
        // A coordenação abre dashboard.wallets mas só vê a sua rede (walletValuesFor
        // devolve ids): o número da empresa não lhe é entregue.
        $service = app(CeoHomeData::class);
        $this->actingAs($coordinator = $this->user('Coordinator'));
        $this->assertTrue(\App\Http\Middleware\DashboardAccess::allowsRoute($coordinator, 'dashboard.wallets'), 'âncora');
        $this->assertNull($service->for($coordinator)['wallet']);
        $this->assertFalse($service->for($coordinator)['can']['wallets']);

        $this->actingAs($ceo = $this->user('CEO'));
        $this->assertNotNull($service->for($ceo)['wallet']);
    }

    // ------------------------------------------------------------------ §7.12 — nada vaza para outra página inicial

    public function test_no_other_team_leaks_into_a_non_ceo_home(): void
    {
        $director = $this->user('TeamDirector');
        $other = $this->user('Consultant');
        $this->policy(['user_id' => $other->id, 'base_api' => 777]);
        $lead = Lead::create(['name' => 'Zulmira Quintanilha Leak', 'status' => 'novo', 'source' => 'manual']);
        DB::table('leads')->where('id', $lead->id)->update(['owner_id' => $other->id]);

        $response = $this->actingAs($director)->get(route('homepage'))->assertOk();
        $response->assertInertia(function (Assert $page) {
            $this->assertNotSame('Home2/Ceo', $page->toArray()['component']);
            $page->missing('ceoHome');
        });
        $this->assertStringNotContainsString('Zulmira Quintanilha Leak', $response->getContent());
        $this->assertStringNotContainsString('"premiums"', $response->getContent());
    }

    // ------------------------------------------------------------------ §7.13 — orçamento de consultas

    public function test_query_count_is_bounded(): void
    {
        $ceo = $this->user('CEO');
        $ceo->getRoleNames();
        $prev = now()->startOfMonth()->subMonth();
        RvsSync::create(['year' => $prev->year, 'month' => $prev->month]);

        $seed = function (int $n): void {
            for ($i = 0; $i < $n; $i++) {
                $seller = $this->user('Consultant');
                $this->policy(['user_id' => $seller->id, 'start_date' => now()->subDays($i % 150)->toDateString(), 'base_api' => 10 + $i]);
                $this->policy(['user_id' => $seller->id, 'start_date' => now()->subMonthNoOverflow()->startOfMonth()->addDays($i % 20)->toDateString()]);
                $this->funding(['user_id' => $seller->id, 'deed_date' => now()->subDays($i % 300)->toDateString()]);
                Proposal::factory()->credit()->create(['credit_manager_id' => null, 'stage' => 'Novo', 'creator_id' => $seller->id]);
                Proposal::factory()->credit()->create(['stage' => 'Escriturado', 'creator_id' => $seller->id]);
                $lead = Lead::create(['name' => "Lead {$i}", 'status' => 'novo', 'source' => 'manual']);
                DB::table('leads')->where('id', $lead->id)->update(['created_at' => now()->subHours(30 + $i)]);
            }
        };

        $service = app(CeoHomeData::class);
        $this->actingAs($ceo);

        $seed(10);
        $small = $this->countQueries(fn () => $service->for($ceo));
        $seed(10);
        $large = $this->countQueries(fn () => $service->for($ceo));

        $this->assertSame($small, $large, 'N+1: o número de consultas cresceu com os dados');
        $this->assertLessThanOrEqual(30, $large);

        // E a página inteira: o custo da home 2.0 é o delta sobre a de hoje, também limitado.
        $withHome = $this->countQueries(fn () => $this->get(route('homepage'))->assertOk());
        config(['features.home_v2_ceo' => false]);
        $withoutHome = $this->countQueries(fn () => $this->get(route('homepage'))->assertOk());
        $this->assertLessThanOrEqual(35, $withHome - $withoutHome);
    }

    // ------------------------------------------------------------------ §7.14 — estados vazios e Mida

    public function test_empty_states(): void
    {
        // Base vazia: o CEO é a raiz (não «sem supervisor») e nunca houve fecho
        // (sem RVS nem comissões) — «Só tu podes decidir» fica mesmo vazio.
        $home = $this->ceoHome($this->user('CEO'));

        $this->assertSame([], $home['needsYou']['groups']);
        $this->assertSame(0, $home['needsYou']['total']);
        $this->assertSame(0, UsersWithoutSupervisorProvider::count());
        $this->assertNull($home['wallet']['overdue']);
        $this->assertSame(0, $home['wallet']['policies']);
        $this->assertSame([0.0, 0.0, 0.0, 0.0, 0.0, 0.0], array_map('floatval', array_column($home['premiums']['months'], 'value')));
        $this->assertNull($home['premiums']['deltaPct']);
        $this->assertNotNull($home['top']);
        $this->assertSame([], $home['top']['rows']);
        $this->assertSame(route('ranking.index'), $home['top']['url']);
    }

    public function test_needs_you_block_is_absent_when_its_engine_is_off(): void
    {
        config(['features.needs_you' => false, 'services.mida.enabled' => true]);
        $this->midaVisibleTo(['CEO']);
        $home = $this->ceoHome($this->user('CEO'));
        $this->assertNull($home['needsYou']);

        // A Mida não afirma o que não contou: B3 está escondido, não vazio.
        $this->assertTrue($home['can']['mida'], 'âncora');
        $this->assertSame('A semana fechou com 0 apólices e 0 escrituras.', $home['mida']['summary']);
        $this->assertStringNotContainsString('espera', $home['mida']['summary']);
        $this->assertStringNotContainsString('decidir', $home['mida']['summary']);
    }

    public function test_top_three_is_the_previous_month_podium_of_the_network(): void
    {
        $ceo = $this->user('CEO');
        $prev = now()->subMonthNoOverflow()->startOfMonth()->addDays(3)->toDateString();
        $a = $this->user('Consultant', ['name' => 'Ana Ribeiro']);
        $b = $this->user('TeamDirector', ['name' => 'Sara Teixeira']);
        $c = $this->user('JuniorDistrictDirector', ['name' => 'Pedro Antunes']);
        $d = $this->user('Consultant', ['name' => 'Quarto Lugar']);
        $backOffice = $this->user('FinancialDirector', ['name' => 'Não Vende']);
        $this->policy(['user_id' => $a->id, 'start_date' => $prev, 'base_api' => 1240]);
        $this->policy(['user_id' => $b->id, 'start_date' => $prev, 'base_api' => 980]);
        $this->policy(['user_id' => $c->id, 'start_date' => $prev, 'base_api' => 760]);
        $this->policy(['user_id' => $d->id, 'start_date' => $prev, 'base_api' => 100]);
        $this->policy(['user_id' => $backOffice->id, 'start_date' => $prev, 'base_api' => 9000]);
        $this->policy(['user_id' => $a->id, 'start_date' => now()->toDateString(), 'base_api' => 5000]); // este mês: fora

        $home = $this->ceoHome($ceo);
        $this->assertSame(['Ana Ribeiro', 'Sara Teixeira', 'Pedro Antunes'], array_column($home['top']['rows'], 'name'));
        $this->assertSame([1240.0, 980.0, 760.0], array_map('floatval', array_column($home['top']['rows'], 'value')));
    }

    public function test_mida_card_follows_mida_access_and_sums_the_week(): void
    {
        config(['services.mida.enabled' => true]);
        $this->midaVisibleTo(['CEO']);
        $ceo = $this->user('CEO', ['supervisor_id' => null]);
        $seller = $this->user('Consultant', ['supervisor_id' => $ceo->id]);
        Carbon::setTestNow(Carbon::parse('2026-11-17 10:00:00', 'Europe/Lisbon'));
        $this->policy(['user_id' => $seller->id, 'start_date' => '2026-11-15']); // dentro
        $this->policy(['user_id' => $seller->id, 'start_date' => '2026-11-11']); // há 6 dias: o 1.º dia da semana, dentro
        $this->policy(['user_id' => $seller->id, 'start_date' => '2026-11-10']); // há 7 dias: fora (7 dias = hoje + 6)
        $this->policy(['user_id' => $seller->id, 'start_date' => '2026-11-20']); // futuro: fora
        $this->funding(['deed_date' => '2026-11-16']);
        $this->funding(['deed_date' => '2026-10-28']); // fora

        $home = $this->ceoHome($ceo);
        $this->assertTrue($home['can']['mida'], 'o CEO está em «Quem vê a Mida»: o cartão existe, sem ramo if/else');
        $this->assertSame('A semana fechou com 2 apólices e 1 escritura. Hoje não há nada à tua espera.', $home['mida']['summary']);
        $this->assertSame(CeoHomeData::MIDA_QUESTIONS, $home['mida']['questions']);
        $this->assertNotNull($home['top']);

        // Com algo por decidir, a frase conta os GRUPOS (uma coisa = uma linha).
        // creator_id explícito: a fábrica criaria um utilizador sem supervisor, que
        // é ele próprio uma segunda linha («pessoas sem supervisor»).
        Proposal::factory()->credit()->create(['credit_manager_id' => null, 'stage' => 'Novo', 'creator_id' => $seller->id]);
        $this->assertStringEndsWith('Há 1 coisa que só tu podes decidir hoje.', $this->ceoHome($ceo)['mida']['summary']);

        // Fora da lista «Quem vê a Mida» o widget não monta (midaEnabled = forUser): sem cartão,
        // e a coluna lateral fica só com o Top 3 (§6).
        $this->midaVisibleTo(['Consultant']);
        $home = $this->ceoHome($ceo);
        $this->assertFalse($home['can']['mida']);
        $this->assertNull($home['mida']);
        $this->assertNotNull($home['top']);

        // Mida desligada no ambiente: idem, seja qual for a lista.
        $this->midaVisibleTo(['CEO']);
        config(['services.mida.enabled' => false]);
        $this->assertNull($this->ceoHome($ceo)['mida']);
    }

    public function test_mida_card_gate_is_the_widget_gate_not_the_academy_door(): void
    {
        // MidaAccess::chatForUser abre também ao formando na Academia; o widget que
        // os botões do cartão abrem monta com forUser. O cartão segue o widget.
        config(['services.mida.enabled' => true]);
        $this->midaVisibleTo(['Consultant']);
        $ceo = $this->user('CEO');
        $ceo->assignRole('Trainee');
        $candidate = \App\Models\AcademyCandidate::create(['nome_completo' => $ceo->name, 'email' => $ceo->email, 'contacto' => '910000000', 'status' => 'registered']);
        \App\Models\AcademyTrainee::create(['candidate_id' => $candidate->id, 'user_id' => $ceo->id, 'registration_date' => now()->toDateString(), 'status' => 'in_training']);
        $ceo = $ceo->fresh();

        $this->assertTrue(\App\Support\MidaAccess::chatForUser($ceo), 'âncora: a porta da Academia abre');
        $this->assertFalse(\App\Support\MidaAccess::forUser($ceo), 'âncora: o widget não monta');
        $this->assertNull($this->ceoHome($ceo)['mida']);
    }
}
