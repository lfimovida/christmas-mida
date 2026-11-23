<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\FundingProposal;
use App\Models\GeneralSetting;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\MidaConversation;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\Contracts\MidaProvider;
use Database\Seeders\CommissionStatusSeeder;
use Database\Seeders\ProposalStatusSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tests\Fixtures\MidaFakeProvider;

/**
 * Query-level scoping of Mida's read tools.
 *
 * The catalog test pins WHICH tools a role is offered; this one pins WHAT they
 * return. Every case seeds a second, unrelated agent whose data must never
 * appear — without that second agent the assertions still pass with the scope
 * clause deleted, which is exactly how a dropped `where('user_id', …)` reaches
 * production. A tool answers questions about money and clients, so a leak here
 * is not a cosmetic bug.
 */
class MidaToolScopingTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $agent;
    private User $otherAgent;
    private User $director;
    private User $creditManager;
    private CommissionStatus $pendingPayment;

    // The lifecycle fence commits independently of RefreshDatabase rollback.
    private static int $linkedDiagnosticSequence = 987654320;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'FinancialDirector', 'Consultant', 'TeamDirector', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        // Reference rows the application cannot run without: production seeds them from the
        // container entrypoint, and RefreshDatabase wipes them. Without the proposal statuses
        // every process-creating path fails with ModelNotFoundException, which is a test
        // artefact rather than a real defect.
        // Order matters: ProposalStatusSeeder resolves the sector BY NAME, so with no sectors it
        // silently seeds nothing and every process path then dies on a missing status.
        //
        // The sector ids are PINNED rather than seeded: ProcessManagementController::store()
        // hardcodes business_sector_id = 2 for funding, and RefreshDatabase rolls rows back without
        // resetting MySQL's auto-increment, so a plain seeder hands out 3, 4, 5... as the suite runs
        // and the controller then writes a sector this fixture does not have.
        \App\Models\BusinessSector::insert([
            ['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances'],
            ['id' => 2, 'name' => 'Financiamentos', 'slug' => 'fundings'],
        ]);
        $this->seed(ProposalStatusSeeder::class);

        $this->ceo = User::factory()->create(['name' => 'Chefia']);
        $this->ceo->assignRole('CEO');

        $this->director = User::factory()->create(['name' => 'Diretor de Equipa']);
        $this->director->assignRole('TeamDirector');

        $this->agent = User::factory()->create(['name' => 'Agente Próprio', 'supervisor_id' => $this->director->id, 'can_access_insurance' => true]);
        $this->agent->assignRole('Consultant');

        $this->otherAgent = User::factory()->create(['name' => 'Agente Alheio']);
        $this->otherAgent->assignRole('Consultant');

        // Wave 8: the roles that may CREATE and edit a credit process.
        $this->creditManager = User::factory()->create(['name' => 'Gestora de Crédito']);
        $this->creditManager->assignRole('CreditManager');

        $this->seed(CommissionStatusSeeder::class);
        $this->pendingPayment = CommissionStatus::where('slug', 'pending-payment')->firstOrFail();
    }

    private function registry(): MidaToolRegistry
    {
        return app(MidaToolRegistry::class);
    }

    /**
     * Run a tool and decode its JSON payload.
     *
     * NOT named call(): Illuminate\Foundation\Testing\TestCase declares a public
     * call(), and a private override of it is a fatal error at class-load time —
     * which silently made this whole file unloadable.
     */
    private function runTool(string $tool, array $args, User $user): array
    {
        $result = $this->registry()->execute($tool, $args, $user);

        return [$result['ok'], json_decode($result['content'], true)];
    }

    private function commissionFor(User $user, int $year, int $month, float $net): Commission
    {
        return Commission::create([
            'user_id' => $user->id,
            'commission_status_id' => $this->pendingPayment->id,
            'year' => $year,
            'month' => $month,
            'gross_commission' => $net,
            'net_amount' => $net,
            'retention_fund' => 0,
            'commission_refund_total' => 0,
            'total_api' => 0,
            'total_charged' => 0,
        ]);
    }

    private function policyLine(Commission $commission, User $user, string $number, float $commissionValue): CommissionPolicy
    {
        return CommissionPolicy::create([
            'commission_id' => $commission->id,
            'user_id' => $user->id,
            'status' => 'A',
            'type' => 'P',
            'policy_number' => $number,
            'start_date' => '2026-01-01',
            'nif' => '999999990',
            'insurance_type' => 'Vida Pleno',
            'payment_splitting' => 'Anual',
            'total_api' => 1000,
            'total_commission' => $commissionValue,
            'charged_base_ammount' => 0,
            'base_api' => 1000,
            'base_rate' => 0.12,
            'base_commission' => $commissionValue,
            'charged_complementary_ammount' => 0,
            'complementary_api' => 0,
            'complementary_rate' => 0,
            'complementary_commission' => 0,
            'months_paid' => 1,
        ]);
    }

    // ------------------------------------------------------------ comissões --

    public function test_a_consultant_reads_his_own_published_commission(): void
    {
        $this->commissionFor($this->agent, 2026, 5, 100.00);
        GeneralSetting::publishCommissionMonth(2026, 5);

        [$ok, $data] = $this->runTool('get_commission_summary', ['year' => 2026, 'month' => 5], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame('Agente Próprio', $data['user']);
        $this->assertSame(100.0, (float) $data['net_amount']);
    }

    /** LF-100952 (t44) — a month generated without payment says so, so Mida does not ask for a recibo of 0 €. */
    public function test_commission_tools_say_when_a_month_was_generated_without_payment(): void
    {
        $this->commissionFor($this->agent, 2026, 5, 100.00);
        $this->commissionFor($this->agent, 2026, 4, 0.00)->forceFill(['payout_off' => true])->save();
        GeneralSetting::publishCommissionMonth(2026, 4);
        GeneralSetting::publishCommissionMonth(2026, 5);

        [$ok, $paid] = $this->runTool('get_commission_summary', ['year' => 2026, 'month' => 5], $this->agent);
        [, $off] = $this->runTool('get_commission_summary', ['year' => 2026, 'month' => 4], $this->agent);
        $this->assertTrue($ok);
        $this->assertFalse($paid['payout_off']);
        $this->assertTrue($off['payout_off']);

        [$ok, $months] = $this->runTool('list_commission_months', [], $this->agent);
        $this->assertTrue($ok);
        $this->assertSame([5 => false, 4 => true], collect($months['months'])->mapWithKeys(fn ($m) => [$m['month'] => $m['payout_off']])->all());
    }

    public function test_an_unpublished_month_is_hidden_from_a_consultant_but_not_from_the_ceo(): void
    {
        $this->commissionFor($this->agent, 2026, 6, 250.00);

        [$ok, $data] = $this->runTool('get_commission_summary', ['year' => 2026, 'month' => 6], $this->agent);
        $this->assertFalse($ok);
        $this->assertStringContainsString('publicada', $data['error']);

        // The CEO reads the same month regardless of publication.
        [$ok, $data] = $this->runTool('get_commission_summary', ['year' => 2026, 'month' => 6, 'user_id' => $this->agent->id], $this->ceo);
        $this->assertTrue($ok);
        $this->assertSame(250.0, (float) $data['net_amount']);
    }

    /** LF-101034: «o mês passado ainda não foi publicado» names the month that is. */
    public function test_a_missing_month_names_the_latest_published_one_and_nothing_beyond_it(): void
    {
        $this->commissionFor($this->agent, 2026, 4, 90.00);
        $this->commissionFor($this->agent, 2026, 5, 100.00);
        $this->commissionFor($this->agent, 2026, 6, 250.00);   // not published
        $this->commissionFor($this->otherAgent, 2026, 8, 999.00);
        GeneralSetting::publishCommissionMonth(2026, 4);
        GeneralSetting::publishCommissionMonth(2026, 5);
        GeneralSetting::publishCommissionMonth(2026, 8);       // published, but only the other agent has it

        // Unpublished month.
        [$ok, $data] = $this->runTool('get_commission_summary', ['year' => 2026, 'month' => 6], $this->agent);
        $this->assertFalse($ok);
        $this->assertStringContainsString('ainda não foi publicada', $data['error']);
        $this->assertStringContainsString('mais recente é 05/2026 (publicado)', $data['error']);

        // Published month in which this agent has no commission: still his own latest, never the other agent's 08.
        [$ok, $data] = $this->runTool('get_commission_summary', ['year' => 2026, 'month' => 8], $this->agent);
        $this->assertFalse($ok);
        $this->assertStringContainsString('mais recente é 05/2026', $data['error']);
        $this->assertStringNotContainsString('999', json_encode($data));
    }

    /** Review t43: the CEO sees unpublished months, so the hint must not call one «publicado»; year beats month. */
    public function test_for_the_ceo_the_hint_says_when_the_latest_month_is_unpublished(): void
    {
        $this->commissionFor($this->agent, 2025, 12, 80.00);
        $this->commissionFor($this->agent, 2026, 1, 120.00);   // not published
        GeneralSetting::publishCommissionMonth(2025, 12);

        [$ok, $data] = $this->runTool('get_commission_summary', ['year' => 2026, 'month' => 3, 'user_id' => $this->agent->id], $this->ceo);

        $this->assertFalse($ok);
        $this->assertStringContainsString('mais recente é 01/2026 (ainda não publicado', $data['error']);
        $this->assertStringNotContainsString('12/2025', $data['error']);
    }

    public function test_with_nothing_published_it_says_so(): void
    {
        $this->commissionFor($this->agent, 2026, 6, 250.00);   // not published

        [$ok, $data] = $this->runTool('get_commission_summary', ['year' => 2026, 'month' => 6], $this->agent);

        $this->assertFalse($ok);
        $this->assertStringContainsString('Ainda não há nenhuma comissão publicada', $data['error']);
        $this->assertStringNotContainsString('06/2026', $data['error']);
    }

    public function test_a_consultant_cannot_read_another_consultants_commission(): void
    {
        $this->commissionFor($this->otherAgent, 2026, 5, 777.77);
        GeneralSetting::publishCommissionMonth(2026, 5);

        [$ok, $data] = $this->runTool(
            'get_commission_summary',
            ['year' => 2026, 'month' => 5, 'user_id' => $this->otherAgent->id],
            $this->agent
        );

        $this->assertFalse($ok);
        $this->assertStringNotContainsString('777', json_encode($data));
    }

    public function test_a_team_director_cannot_read_a_subordinates_commission(): void
    {
        // Deliberate: there is no team-level scoping anywhere in the commission
        // domain — /comissoes is self-only for everybody but CEO/FD — so the tool
        // must not invent one.
        $this->commissionFor($this->agent, 2026, 5, 321.00);
        GeneralSetting::publishCommissionMonth(2026, 5);

        [$ok] = $this->runTool(
            'get_commission_summary',
            ['year' => 2026, 'month' => 5, 'user_id' => $this->agent->id],
            $this->director
        );

        $this->assertFalse($ok);
    }

    public function test_commission_months_listing_only_returns_published_months_of_the_caller(): void
    {
        $this->commissionFor($this->agent, 2026, 4, 10.00);
        $this->commissionFor($this->agent, 2026, 5, 20.00);
        $this->commissionFor($this->otherAgent, 2026, 4, 999.00);
        GeneralSetting::publishCommissionMonth(2026, 4);

        [$ok, $data] = $this->runTool('list_commission_months', [], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame(1, $data['returned']);
        $this->assertSame(4, $data['months'][0]['month']);
        $this->assertStringNotContainsString('999', json_encode($data));
    }

    public function test_commission_policy_lines_are_scoped_to_the_callers_commission(): void
    {
        $mine = $this->commissionFor($this->agent, 2026, 5, 100.00);
        $theirs = $this->commissionFor($this->otherAgent, 2026, 5, 900.00);
        $this->policyLine($mine, $this->agent, 'AP-0001', 50.00);
        $this->policyLine($theirs, $this->otherAgent, 'AP-9999', 900.00);
        GeneralSetting::publishCommissionMonth(2026, 5);

        [$ok, $data] = $this->runTool('list_commission_policies', ['year' => 2026, 'month' => 5], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame(1, $data['returned']);
        $this->assertSame('AP-0001', $data['lines'][0]['policy_number']);
        $this->assertStringNotContainsString('AP-9999', json_encode($data));
    }

    public function test_debt_and_retention_is_self_scoped(): void
    {
        [$ok, $data] = $this->runTool('get_debt_and_retention', ['user_id' => $this->otherAgent->id], $this->agent);

        $this->assertFalse($ok);

        [$ok, $data] = $this->runTool('get_debt_and_retention', [], $this->agent);
        $this->assertTrue($ok);
        $this->assertSame('Agente Próprio', $data['user']);
    }

    // --------------------------------------------------------------- leads --

    private function leadFor(?User $owner, string $name, array $extra = []): Lead
    {
        return Lead::create(array_merge([
            'name' => $name,
            'source' => 'pessoal',
            'interest' => 'seguro',
            'status' => 'novo',
            'pool_state' => 'none',
            'owner_id' => $owner?->id,
        ], $extra));
    }

    public function test_a_consultant_does_not_see_another_consultants_owned_lead(): void
    {
        $this->leadFor($this->agent, 'Cliente Meu');
        $this->leadFor($this->otherAgent, 'Cliente Alheio');

        [$ok, $data] = $this->runTool('list_leads', [], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame(1, $data['total_matching']);
        $this->assertSame('Cliente Meu', $data['leads'][0]['name']);
    }

    public function test_a_lead_sitting_in_the_central_pool_is_visible_to_everyone(): void
    {
        $this->leadFor(null, 'Lead do Centro', ['source' => 'centro_lf', 'pool_state' => 'pool']);

        [$ok, $data] = $this->runTool('list_leads', [], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame('Lead do Centro', $data['leads'][0]['name']);
    }

    /**
     * LF-100889 (DEV 15/11): a Consultor with no lead of his own heard «tem 2
     * leads novas» for a rescued pool lead owned by someone else and an
     * unassigned one. Each row now says whose it is.
     */
    public function test_each_lead_row_says_whose_it_is(): void
    {
        $this->leadFor($this->agent, 'Minha por dono');
        $this->leadFor(null, 'Minha atribuída', ['assigned_consultant_id' => $this->agent->id]);
        $this->leadFor($this->otherAgent, 'Resgatada no centro', ['pool_state' => 'resgatada']);
        // Rescued from the caller: back in the centre, no longer his (pool checked first).
        $this->leadFor($this->agent, 'Minha resgatada', ['pool_state' => 'resgatada']);
        $this->leadFor(null, 'Do centro', ['source' => 'centro_lf', 'pool_state' => 'pool']);
        $this->leadFor(null, 'Sem dono');

        [$ok, $data] = $this->runTool('list_leads', [], $this->agent);
        $this->assertTrue($ok);
        $whose = collect($data['leads'])->pluck('whose', 'name')->sortKeys()->all();
        $this->assertSame([
            'Do centro' => 'centro_de_leads',
            'Minha atribuída' => 'sua',
            'Minha por dono' => 'sua',
            'Minha resgatada' => 'centro_de_leads',
            'Resgatada no centro' => 'centro_de_leads',
            'Sem dono' => 'por_atribuir',
        ], $whose);

        // The director sees the same consultant's lead as his structure's.
        [$ok, $data] = $this->runTool('list_leads', ['search' => 'Minha por dono'], $this->director);
        $this->assertTrue($ok);
        $this->assertSame('estrutura', $data['leads'][0]['whose']);
    }

    /** LF-100889: the week window is applied by the server, inclusive on both ends. */
    public function test_list_leads_filters_by_creation_date(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-15 12:00:00'));
        foreach (['Antes' => '2026-11-05 10:00:00', 'Primeiro dia' => '2026-11-09 00:00:01',
            'Meio' => '2026-11-12 18:00:00', 'Último dia' => '2026-11-15 23:59:00', 'Depois' => '2026-11-16 08:00:00'] as $name => $at) {
            $lead = $this->leadFor($this->agent, $name);
            $lead->forceFill(['created_at' => $at])->saveQuietly();
        }

        [$ok, $data] = $this->runTool('list_leads', ['created_from' => '2026-11-09', 'created_to' => '2026-11-15'], $this->agent);
        $this->assertTrue($ok);
        $this->assertSame(3, $data['total_matching']);
        $this->assertEqualsCanonicalizing(['Primeiro dia', 'Meio', 'Último dia'], collect($data['leads'])->pluck('name')->all());

        // A malformed date is ignored, never turned into an empty or wrong window.
        [$ok, $data] = $this->runTool('list_leads', ['created_from' => '2026-02-30', 'created_to' => 'ontem'], $this->agent);
        $this->assertTrue($ok);
        $this->assertSame(5, $data['total_matching']);
    }

    public function test_lead_pipeline_counts_respect_the_same_scope(): void
    {
        $this->leadFor($this->agent, 'Meu 1');
        $this->leadFor($this->agent, 'Meu 2', ['status' => 'ganho']);
        $this->leadFor($this->otherAgent, 'Alheio', ['status' => 'ganho']);

        [$ok, $data] = $this->runTool('get_leads_pipeline_counts', [], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame(2, $data['total']);
        $this->assertSame(1, $data['by_status']['novo']);
        $this->assertSame(1, $data['by_status']['ganho']);
    }

    /**
     * LF-100503 — um [Consultor + Super Gestor(a) de Crédito] vê o mesmo no
     * Centro de Leads (/leads), no separador Leads do dashboard e na Mida. O
     * Consultant foi criado antes do CreditManager (id mais baixo), por isso
     * `getRoleNames()->first()` devolvia o Consultant e as cópias da regra só
     * lhe mostravam as suas.
     */
    public function test_multi_role_distributor_counts_agree_on_leads_dashboard_and_mida(): void
    {
        // /leads lista os responsáveis possíveis por papel (User::role exige que existam).
        foreach ([
            'JuniorDistrictDirector', 'Coordinator', 'OperationsDirector', 'NationalCoordinator',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector', 'CreditTeamManager',
            'NorthCoordinator', 'SouthCoordinator', 'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $multi = User::factory()->create(['name' => 'Consultor e Gestora']);
        $multi->assignRole('Consultant');
        $multi->assignRole('CreditManager');
        $this->leadFor($multi, 'Lead Própria');
        $this->leadFor($this->otherAgent, 'Lead Alheia');
        $this->leadFor($this->agent, 'Lead de Outro', ['status' => 'ganho']);

        $this->actingAs($multi)->get(route('leads.index'))->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->has('leads', 3));
        $this->actingAs($multi)->get(route('dashboard.leads'))->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('resultados.kpis.total', 3));

        [$ok, $data] = $this->runTool('list_leads', [], $multi);
        $this->assertTrue($ok);
        $this->assertSame(3, $data['total_matching']);

        [$ok, $data] = $this->runTool('get_leads_pipeline_counts', [], $multi);
        $this->assertTrue($ok);
        $this->assertSame(3, $data['total']);
    }

    /** LF-100503 — o que pode alterar em /leads, pode pedir à Mida (e o contrário). */
    public function test_multi_role_distributor_may_update_through_mida_what_leads_lets_them_update(): void
    {
        $multi = User::factory()->create();
        $multi->assignRole('Consultant');
        $multi->assignRole('CreditManager');
        $lead = $this->leadFor($this->otherAgent, 'Lead Alheia');

        [$ok, $data] = $this->runTool(
            'update_lead_status',
            ['lead_id' => $lead->id, 'status' => 'contactado', 'dry_run' => true],
            $multi
        );
        $this->assertTrue($ok, json_encode($data));
        $this->assertTrue($data['dry_run']);

        $this->actingAs($multi)
            ->patch(route('leads.move', $lead->id), ['status' => 'contactado'])
            ->assertRedirect();
        $this->assertSame('contactado', $lead->fresh()->status);
    }

    // -------------------------------------------------------------- equipa --

    public function test_a_team_director_sees_his_downline_and_nobody_else(): void
    {
        [$ok, $data] = $this->runTool('list_team_members', [], $this->director);

        $this->assertTrue($ok);
        $this->assertSame(1, $data['total_matching']);
        $this->assertSame('Agente Próprio', $data['members'][0]['name']);
    }

    /**
     * LF-100264 — a Mida segue o que a plataforma OFERECE ao papel: para ver,
     * a equipa de um Diretor de Equipa é a estrutura toda (o separador Equipa,
     * /processos), por isso as ferramentas de LEITURA chegam ao 2.º nível. As
     * de ESCRITA continuam nos diretos, como canEditProposal() no controlador.
     */
    private function secondLevelUnderTheDirector(): User
    {
        $deep = User::factory()->create(['name' => 'Agente de Segundo Nível', 'supervisor_id' => $this->agent->id]);
        $deep->assignRole('Consultant');

        return $deep;
    }

    public function test_list_team_members_of_a_team_director_reaches_the_second_level(): void
    {
        $deep = $this->secondLevelUnderTheDirector();

        [$ok, $data] = $this->runTool('list_team_members', [], $this->director);

        $this->assertTrue($ok);
        $this->assertSame(2, $data['total_matching']);
        $this->assertEqualsCanonicalizing(
            [$this->agent->id, $deep->id],
            collect($data['members'])->pluck('id')->all()
        );
    }

    public function test_team_production_of_a_team_director_counts_the_second_level(): void
    {
        $this->secondLevelUnderTheDirector();

        [$ok, $data] = $this->runTool('get_production_summary', ['scope' => 'team'], $this->director);

        $this->assertTrue($ok);
        // O próprio, o direto e o de 2.º nível; o alheio fica de fora.
        $this->assertSame(3, $data['people']);
    }

    public function test_a_team_director_reads_a_second_level_process_but_cannot_act_on_it(): void
    {
        $deep = $this->secondLevelUnderTheDirector();
        $deepProcess = $this->fundingProposalFor($deep);
        $ownTeamProcess = $this->fundingProposalFor($this->agent);
        $outside = $this->fundingProposalFor($this->otherAgent);

        // LER (visibleProposalsQuery): o processo do 2.º nível abre.
        [$ok, $data] = $this->runTool('get_process', ['id' => $deepProcess->id], $this->director);
        $this->assertTrue($ok, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame($deepProcess->id, $data['id']);

        [$ok] = $this->runTool('get_process', ['id' => $outside->id], $this->director);
        $this->assertFalse($ok, 'um processo alheio abriu');

        // ESCREVER (actionableProposalsQuery): nem a pré-visualização.
        [$ok, $data] = $this->runTool(
            'update_process_priority',
            ['process_id' => $deepProcess->id, 'priority' => 'alta', 'dry_run' => true],
            $this->director
        );
        $this->assertFalse($ok);
        $this->assertStringContainsString('não encontrado', $data['error']);

        // Âncora: no processo do direto a pré-visualização sai.
        [$ok, $data] = $this->runTool(
            'update_process_priority',
            ['process_id' => $ownTeamProcess->id, 'priority' => 'alta', 'dry_run' => true],
            $this->director
        );
        $this->assertTrue($ok, json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($data['dry_run']);
    }

    public function test_a_consultant_cannot_ask_for_team_production(): void
    {
        [$ok, $data] = $this->runTool('get_production_summary', ['scope' => 'team'], $this->agent);

        $this->assertFalse($ok);
        $this->assertStringContainsString('equipa', $data['error']);
    }

    // -------------------------------------------------- escrita (dry-run) --

    public function test_add_lead_note_previews_without_writing_anything(): void
    {
        $lead = $this->leadFor($this->agent, 'Cliente Meu');

        [$ok, $data] = $this->runTool(
            'add_lead_note',
            ['lead_id' => $lead->id, 'note' => 'Ligar amanhã', 'dry_run' => true],
            $this->agent
        );

        $this->assertTrue($ok);
        $this->assertTrue($data['dry_run']);
        $this->assertSame(0, LeadActivity::where('lead_id', $lead->id)->count());
    }

    public function test_add_lead_note_without_dry_run_argument_still_only_previews(): void
    {
        $lead = $this->leadFor($this->agent, 'Cliente Meu');

        [$ok, $data] = $this->runTool('add_lead_note', ['lead_id' => $lead->id, 'note' => 'Nota'], $this->agent);

        $this->assertTrue($ok);
        $this->assertTrue($data['dry_run']);
        $this->assertSame(0, LeadActivity::where('lead_id', $lead->id)->count());
    }

    public function test_add_lead_note_refuses_a_lead_outside_the_callers_structure(): void
    {
        $lead = $this->leadFor($this->otherAgent, 'Cliente Alheio');

        [$ok] = $this->runTool(
            'add_lead_note',
            ['lead_id' => $lead->id, 'note' => 'Nota', 'dry_run' => true],
            $this->agent
        );

        $this->assertFalse($ok);
    }

    public function test_add_lead_note_persists_once_confirmed(): void
    {
        $this->actingAs($this->agent);
        $lead = $this->leadFor($this->agent, 'Cliente Meu');

        [$ok] = $this->runTool(
            'add_lead_note',
            ['lead_id' => $lead->id, 'note' => 'Ligou, ficou de pensar', 'dry_run' => false],
            $this->agent
        );

        $this->assertTrue($ok);
        $this->assertSame(1, LeadActivity::where('lead_id', $lead->id)->where('event', 'note')->count());
    }

    // ------------------------------------------ wave 8: criar processo de crédito --

    /** The full set of fields the create form requires. */
    private function creditProcessArgs(array $overrides = []): array
    {
        return array_merge([
            'client_name' => 'Maria Silva',
            'client_birth_date' => '1985-04-12',
            'client_email' => 'maria.silva@example.test',
            'client_phone' => '912345678',
            'requested_capital' => 150000,
        ], $overrides);
    }

    private function seedCreditProcessLookups(): void
    {
        // setUp() already pinned the sectors and seeded the statuses; this is a no-op kept so the
        // tests that need the lookups say so at the point of use.
        $this->seed(\Database\Seeders\ProposalStatusSeeder::class);
    }

    /**
     * The id of the "Financiamentos" sector. Never hardcode it: RefreshDatabase rolls the
     * rows back but MySQL keeps the auto-increment counter, so the id drifts up as the
     * suite runs and any fixed number stops matching after the first test.
     */
    private function fundingSectorId(): int
    {
        return (int) \App\Models\BusinessSector::where('slug', 'fundings')->firstOrFail()->id;
    }

    public function test_create_credit_process_asks_for_the_missing_fields_and_writes_nothing(): void
    {
        $before = Proposal::count();

        [$ok, $data] = $this->runTool(
            'create_credit_process',
            ['client_name' => 'Maria Silva', 'dry_run' => true],
            $this->creditManager
        );

        $this->assertTrue($ok);
        $this->assertSame('missing_fields', $data['status']);

        $asked = array_column($data['missing_fields'], 'field');
        $this->assertContains('client_birth_date', $asked);
        $this->assertContains('client_email', $asked);
        $this->assertContains('client_phone', $asked);
        $this->assertContains('requested_capital', $asked);
        $this->assertNotContains('client_name', $asked);

        // Every asked-for field carries a human label for Mida to read out.
        foreach ($data['missing_fields'] as $field) {
            $this->assertNotEmpty($field['label']);
        }

        $this->assertSame($before, Proposal::count());
    }

    public function test_create_credit_process_asks_for_the_second_holder_only_when_requested(): void
    {
        [, $data] = $this->runTool(
            'create_credit_process',
            $this->creditProcessArgs(['has_second_holder' => true, 'dry_run' => true]),
            $this->creditManager
        );

        $this->assertSame('missing_fields', $data['status']);
        $this->assertContains('second_holder_name', array_column($data['missing_fields'], 'field'));
    }

    public function test_create_credit_process_refuses_a_financing_type_outside_the_enum(): void
    {
        [$ok, $data] = $this->runTool(
            'create_credit_process',
            $this->creditProcessArgs(['financing_type' => 'Crédito Mágico', 'dry_run' => true]),
            $this->creditManager
        );

        $this->assertTrue($ok);
        $this->assertSame('invalid_fields', $data['status']);
        $this->assertSame(0, Proposal::count());
    }

    public function test_create_credit_process_previews_without_creating_anything(): void
    {
        [$ok, $data] = $this->runTool(
            'create_credit_process',
            $this->creditProcessArgs(['dry_run' => true]),
            $this->creditManager
        );

        $this->assertTrue($ok);
        $this->assertTrue($data['dry_run']);
        $this->assertSame('Maria Silva', $data['preview']['cliente']);
        // The preview must say out loud that an e-mail leaves for the client.
        $this->assertStringContainsString('RGPD', $data['preview']['efeitos']);
        $this->assertSame(0, Proposal::count());
    }

    public function test_create_credit_process_without_dry_run_argument_still_only_previews(): void
    {
        [$ok, $data] = $this->runTool('create_credit_process', $this->creditProcessArgs(), $this->creditManager);

        $this->assertTrue($ok);
        $this->assertTrue($data['dry_run']);
        $this->assertSame(0, Proposal::count());
    }

    public function test_a_consultant_cannot_create_a_credit_process(): void
    {
        [$ok, $data] = $this->runTool(
            'create_credit_process',
            $this->creditProcessArgs(['dry_run' => false]),
            $this->agent
        );

        $this->assertFalse($ok);
        $this->assertStringContainsString('permissão', $data['error']);
        $this->assertSame(0, Proposal::count());
    }

    public function test_create_credit_process_creates_exactly_the_expected_rows(): void
    {
        $this->seedCreditProcessLookups();
        $this->actingAs($this->creditManager);

        [$ok, $data] = $this->runTool(
            'create_credit_process',
            $this->creditProcessArgs(['dry_run' => false, 'priority' => 'alta', 'down_payment' => 20000]),
            $this->creditManager
        );

        $this->assertTrue($ok, json_encode($data));
        $this->assertArrayHasKey('process_id', $data);
        $this->assertSame('/processos/detalhe/'.Proposal::findOrFail($data['process_id'])->detailKey(), $data['url']);

        $proposal = Proposal::findOrFail($data['process_id']);
        $this->assertSame($this->fundingSectorId(), (int) $proposal->business_sector_id);
        $this->assertSame($this->creditManager->id, (int) $proposal->creator_id);
        $this->assertSame('alta', $proposal->priority);

        $funding = FundingProposal::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertEquals(150000, (float) $funding->requested_capital);
        // LF-1588: loan_capital = requested (the entry is not subtracted).
        $this->assertEquals(150000, (float) $funding->loan_capital);

        $holders = AccountHolder::where('funding_proposal_id', $funding->id)->get();
        $this->assertCount(1, $holders);
        $this->assertSame('Maria Silva', $holders->first()->name);
        $this->assertTrue((bool) $holders->first()->first_holder);
    }

    public function test_create_credit_process_reports_a_validation_failure_as_a_structured_error(): void
    {
        $this->seedCreditProcessLookups();
        $this->actingAs($this->creditManager);

        // A birth date in the future passes our field spec (it is filled in) and
        // is caught by the controller's own rules — which must surface as a tool
        // error, not as an uncaught ValidationException.
        [$ok, $data] = $this->runTool(
            'create_credit_process',
            $this->creditProcessArgs(['client_birth_date' => '2999-01-01', 'dry_run' => false]),
            $this->creditManager
        );

        $this->assertFalse($ok);
        $this->assertArrayHasKey('error', $data);
        $this->assertStringContainsString('Valida', $data['error']);
        $this->assertSame(0, Proposal::count());
    }

    // -------------------------------------------- wave 8: outras acções em processos --

    public function test_a_consultant_cannot_touch_another_agents_process(): void
    {
        $this->seedCreditProcessLookups();
        $proposal = $this->fundingProposalFor($this->otherAgent);

        foreach ([
            ['update_process_funding_details', ['financing_type' => 'Transferência']],
            ['update_process_pending_side', ['pending_side' => 'Banco']],
            ['add_process_account_holder', []],
        ] as [$tool, $extra]) {
            // The Consultant is not even offered these tools; execute() must say so.
            [$ok] = $this->runTool($tool, $extra + ['process_id' => $proposal->id, 'dry_run' => true], $this->agent);
            $this->assertFalse($ok, $tool);
        }
    }

    public function test_a_team_director_cannot_preview_a_funding_change_on_an_outside_process(): void
    {
        $this->seedCreditProcessLookups();
        $outside = $this->fundingProposalFor($this->otherAgent);

        [$ok, $data] = $this->runTool(
            'update_process_funding_details',
            ['process_id' => $outside->id, 'financing_type' => 'Transferência', 'dry_run' => true],
            $this->director
        );

        $this->assertFalse($ok);
        $this->assertStringContainsString('não encontrado', $data['error']);
    }

    public function test_update_process_stage_demands_a_reason_before_closing_a_process(): void
    {
        $this->seedCreditProcessLookups();
        $proposal = $this->fundingProposalFor($this->creditManager);

        [$ok, $data] = $this->runTool(
            'update_process_stage',
            ['process_id' => $proposal->id, 'stage' => 'Cancelado', 'dry_run' => true],
            $this->creditManager
        );

        $this->assertTrue($ok);
        $this->assertSame('missing_fields', $data['status']);
        $this->assertSame('cancel_reason', $data['missing_fields'][0]['field']);
        $this->assertSame('Novo', $proposal->fresh()->stage);
    }

    public function test_mida_saves_the_notes_of_a_company_process_without_offering_its_type_elsewhere(): void
    {
        $this->seedCreditProcessLookups();
        $proposal = $this->fundingProposalFor($this->creditManager);
        FundingProposal::where('proposal_id', $proposal->id)->update([
            'financing_type' => 'Crédito Empresarial',
            'company_name' => 'Construções Ribeiro, Lda', 'company_nif' => '509876543', 'company_email' => 'geral@ribeiro.pt',
        ]);

        // LF-1494: the stored type is resent on every save and must be accepted.
        // A real write goes through the controller, which reads the session user.
        $this->actingAs($this->creditManager);
        [$ok, $data] = $this->runTool(
            'update_process_funding_details',
            ['process_id' => $proposal->id, 'notes' => 'Banco pediu IES de 2025.', 'dry_run' => false],
            $this->creditManager
        );
        $this->assertTrue($ok, json_encode($data, JSON_UNESCAPED_UNICODE));
        $details = FundingProposal::where('proposal_id', $proposal->id)->first();
        $this->assertSame('Banco pediu IES de 2025.', $details->notes);
        $this->assertSame('Construções Ribeiro, Lda', $details->company_name);

        // A private process still cannot be switched into the back-office type.
        $private = $this->fundingProposalFor($this->creditManager);
        FundingProposal::where('proposal_id', $private->id)->update(['financing_type' => 'Nova Aquisição']);
        [, $data] = $this->runTool(
            'update_process_funding_details',
            ['process_id' => $private->id, 'financing_type' => 'Crédito Empresarial', 'dry_run' => true],
            $this->creditManager
        );
        $this->assertNotSame(true, $data['dry_run'] ?? null);
        $this->assertSame('Nova Aquisição', FundingProposal::where('proposal_id', $private->id)->value('financing_type'));
    }

    public function test_mida_adds_a_managing_partner_not_a_second_holder_on_a_company_process(): void
    {
        $this->seedCreditProcessLookups();
        $proposal = $this->fundingProposalFor($this->creditManager);
        FundingProposal::where('proposal_id', $proposal->id)->update(['financing_type' => 'Crédito Empresarial']);

        [$ok, $data] = $this->runTool('add_process_account_holder', ['process_id' => $proposal->id, 'dry_run' => true], $this->creditManager);
        $this->assertTrue($ok);
        $labels = implode(' | ', array_column($data['missing_fields'], 'label'));
        $this->assertStringContainsString('sócio-gerente', $labels);
        $this->assertStringNotContainsString('2.º titular', $labels);

        [$ok, $data] = $this->runTool('add_process_account_holder', [
            'process_id' => $proposal->id, 'dry_run' => true,
            'name' => 'Dora Quintela', 'email' => 'dora@ribeiro.pt', 'phone' => '913333333', 'birth_date' => '1985-02-02',
        ], $this->creditManager);
        $this->assertTrue($ok);
        $preview = json_encode($data['preview'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('sócio-gerente', $preview);
        $this->assertStringNotContainsString('titular', $preview);
    }

    private function fundingProposalFor(User $creator): Proposal
    {
        $status = \App\Models\ProposalStatus::where('business_sector_id', $this->fundingSectorId())
            ->where('slug', 'funding-pending-validation')->firstOrFail();

        $proposal = Proposal::create([
            'business_sector_id' => $this->fundingSectorId(),
            'creator_id' => $creator->id,
            'assigned_id' => $creator->id,
            'proposal_status_id' => $status->id,
            'stage' => 'Novo',
            'priority' => 'media',
            'pending_side' => 'Cliente',
        ]);

        FundingProposal::create([
            'proposal_id' => $proposal->id,
            'requested_capital' => 100000,
            'loan_capital' => 100000,
        ]);

        return $proposal;
    }

    // ------------------------------------------------------- wave 8: leads --

    public function test_create_lead_asks_for_what_is_missing_and_writes_nothing(): void
    {
        [$ok, $data] = $this->runTool('create_lead', ['name' => 'João Pinto', 'dry_run' => true], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame('missing_fields', $data['status']);
        $this->assertContains('interest', array_column($data['missing_fields'], 'field'));
        $this->assertContains('source', array_column($data['missing_fields'], 'field'));
        $this->assertSame(0, Lead::count());
    }

    public function test_create_lead_refuses_a_lead_with_no_contact_at_all(): void
    {
        [$ok, $data] = $this->runTool(
            'create_lead',
            ['name' => 'João Pinto', 'interest' => 'financiamento', 'source' => 'pessoal', 'dry_run' => true],
            $this->agent
        );

        $this->assertFalse($ok);
        $this->assertStringContainsString('contacto', $data['error']);
        $this->assertSame(0, Lead::count());
    }

    public function test_create_lead_previews_then_persists_once_confirmed(): void
    {
        $this->actingAs($this->agent);

        $args = [
            'name' => 'João Pinto',
            'interest' => 'financiamento',
            'source' => 'pessoal',
            'phone' => '912345678',
        ];

        [$ok, $data] = $this->runTool('create_lead', $args + ['dry_run' => true], $this->agent);
        $this->assertTrue($ok);
        $this->assertTrue($data['dry_run']);
        $this->assertSame(0, Lead::count());

        [$ok, $data] = $this->runTool('create_lead', $args + ['dry_run' => false], $this->agent);
        $this->assertTrue($ok, json_encode($data));
        $this->assertArrayHasKey('lead_id', $data);

        $lead = Lead::findOrFail($data['lead_id']);
        $this->assertSame('João Pinto', $lead->name);
        $this->assertSame($this->agent->id, (int) $lead->owner_id);
    }

    public function test_update_lead_status_refuses_a_lead_outside_the_callers_structure(): void
    {
        $lead = $this->leadFor($this->otherAgent, 'Cliente Alheio');

        [$ok] = $this->runTool(
            'update_lead_status',
            ['lead_id' => $lead->id, 'status' => 'perdido', 'dry_run' => true],
            $this->agent
        );

        $this->assertFalse($ok);
        $this->assertSame('novo', $lead->fresh()->status);
    }

    public function test_update_lead_status_previews_then_moves_the_lead(): void
    {
        $this->actingAs($this->agent);
        $lead = $this->leadFor($this->agent, 'Cliente Meu');

        [$ok, $data] = $this->runTool(
            'update_lead_status',
            ['lead_id' => $lead->id, 'status' => 'perdido', 'dry_run' => true],
            $this->agent
        );
        $this->assertTrue($data['dry_run']);
        $this->assertArrayHasKey('atenção', $data['preview']);
        $this->assertSame('novo', $lead->fresh()->status);

        [$ok] = $this->runTool(
            'update_lead_status',
            ['lead_id' => $lead->id, 'status' => 'perdido', 'dry_run' => false],
            $this->agent
        );

        $this->assertTrue($ok);
        $this->assertSame('perdido', $lead->fresh()->status);
    }

    public function test_update_lead_status_reports_an_unknown_status_as_a_structured_error(): void
    {
        $lead = $this->leadFor($this->agent, 'Cliente Meu');

        [$ok, $data] = $this->runTool(
            'update_lead_status',
            ['lead_id' => $lead->id, 'status' => 'arrumado', 'dry_run' => true],
            $this->agent
        );

        $this->assertTrue($ok);
        $this->assertSame('invalid_fields', $data['status']);
        $this->assertSame('novo', $lead->fresh()->status);
    }

    public function test_record_lead_contact_attempt_previews_then_logs_the_attempt(): void
    {
        $this->actingAs($this->agent);
        $lead = $this->leadFor($this->agent, 'Cliente Meu');

        [, $data] = $this->runTool(
            'record_lead_contact_attempt',
            ['lead_id' => $lead->id, 'outcome' => 'nao_atendeu', 'dry_run' => true],
            $this->agent
        );
        $this->assertTrue($data['dry_run']);
        $this->assertSame(0, LeadActivity::where('lead_id', $lead->id)->count());

        [$ok] = $this->runTool(
            'record_lead_contact_attempt',
            ['lead_id' => $lead->id, 'outcome' => 'nao_atendeu', 'note' => 'Sem resposta', 'dry_run' => false],
            $this->agent
        );

        $this->assertTrue($ok);
        $this->assertGreaterThan(0, LeadActivity::where('lead_id', $lead->id)->count());
    }

    public function test_record_lead_contact_attempt_refuses_an_unclaimed_pool_lead_before_the_preview(): void
    {
        // LF-100657 (#48): a plataforma recusa (findOwnedLead); a Mida não pode
        // mostrar a pré-visualização e falhar só na confirmação.
        $this->actingAs($this->agent);
        $lead = $this->leadFor(null, 'Lead do Centro', ['source' => 'centro_lf', 'pool_state' => 'pool']);

        foreach ([true, false] as $dryRun) {
            [$ok, $data] = $this->runTool(
                'record_lead_contact_attempt',
                ['lead_id' => $lead->id, 'outcome' => 'atendeu', 'dry_run' => $dryRun],
                $this->agent
            );
            $this->assertFalse($ok);
            $this->assertArrayNotHasKey('dry_run', (array) $data);
        }

        $this->assertSame(0, LeadActivity::where('lead_id', $lead->id)->count());
        $this->assertSame(0, (int) $lead->fresh()->attempt_count);
    }

    public function test_convert_lead_refuses_a_lead_outside_the_callers_structure(): void
    {
        $lead = $this->leadFor($this->otherAgent, 'Cliente Alheio', ['interest' => 'financiamento']);

        [$ok] = $this->runTool('convert_lead', ['lead_id' => $lead->id, 'dry_run' => true], $this->agent);

        $this->assertFalse($ok);
        $this->assertSame(0, Proposal::count());
    }

    public function test_convert_lead_refuses_a_closed_lead(): void
    {
        $lead = $this->leadFor($this->agent, 'Cliente Meu', ['interest' => 'financiamento', 'status' => 'perdido']);

        [$ok, $data] = $this->runTool('convert_lead', ['lead_id' => $lead->id, 'dry_run' => true], $this->agent);

        $this->assertFalse($ok);
        $this->assertStringContainsString('ativa', $data['error']);
    }

    /** LF-100312 — uma lead ligada a uma proposta de seguro aponta para a revisão dela, não para um processo. */
    public function test_convert_lead_points_a_linked_insurance_lead_to_its_proposal_review(): void
    {
        $this->seedCreditProcessLookups();
        $insuranceSector = \App\Models\BusinessSector::where('slug', 'insurances')->firstOrFail();
        $proposal = new Proposal();
        $proposal->business_sector_id = $insuranceSector->id;
        $proposal->creator_id = $this->agent->id;
        $proposal->proposal_status_id = \App\Models\ProposalStatus::where('business_sector_id', $insuranceSector->id)->firstOrFail()->id;
        $proposal->save();
        $lead = $this->leadFor($this->agent, 'Cliente Meu', ['status' => 'proposta', 'phone' => '912345678', 'proposal_id' => $proposal->id]);

        [$ok, $data] = $this->runTool('convert_lead', ['lead_id' => $lead->id, 'dry_run' => true], $this->agent);

        $this->assertFalse($ok);
        $this->assertStringContainsString('/proposta/revisao/proposta/seguros/'.$proposal->id, $data['error']);
        $this->assertStringNotContainsString('/processos/detalhe/', $data['error']);
    }

    public function test_convert_lead_previews_then_creates_the_credit_process(): void
    {
        $this->seedCreditProcessLookups();
        $this->actingAs($this->agent);

        $lead = $this->leadFor($this->agent, 'Cliente Meu', [
            'interest' => 'financiamento',
            'phone' => '912345678',
        ]);

        [, $data] = $this->runTool('convert_lead', ['lead_id' => $lead->id, 'dry_run' => true], $this->agent);
        $this->assertTrue($data['dry_run']);
        $this->assertSame(0, Proposal::count());

        [$ok, $data] = $this->runTool('convert_lead', ['lead_id' => $lead->id, 'dry_run' => false], $this->agent);

        $this->assertTrue($ok, json_encode($data));
        $this->assertArrayHasKey('process_id', $data);
        $this->assertSame(1, Proposal::count());
        $this->assertSame((int) $data['process_id'], (int) $lead->fresh()->proposal_id);
    }

    public static function linkedDiagnosticSectors(): array
    {
        return ['insurance' => [1], 'credit' => [2]];
    }

    public static function linkedDiagnosticTurns(): array
    {
        return ['insurance send' => [1, false], 'insurance stream' => [1, true],
            'credit send' => [2, false], 'credit stream' => [2, true]];
    }

    private function linkedDiagnosticLead(int $sector): array
    {
        $proposal = new Proposal();
        $proposal->forceFill([
            'id' => ++self::$linkedDiagnosticSequence, 'business_sector_id' => $sector,
            'creator_id' => $this->agent->id, 'assigned_id' => $this->agent->id,
            'proposal_status_id' => \App\Models\ProposalStatus::where('business_sector_id', $sector)->firstOrFail()->id,
            'stage' => 'Novo',
        ])->save();
        $lead = $this->leadFor($this->agent, 'SYNTHETIC_PRIVATE_DIAGNOSTIC_NAME', [
            'status' => 'proposta', 'phone' => '912345678', 'proposal_id' => $proposal->id,
        ]);

        return [$proposal, $lead];
    }

    #[DataProvider('linkedDiagnosticSectors')]
    public function test_linked_lead_diagnostic_keeps_the_authorized_direct_contract(int $sector): void
    {
        [$proposal, $lead] = $this->linkedDiagnosticLead($sector);
        $result = $this->registry()->execute('convert_lead', ['lead_id' => $lead->id, 'dry_run' => true], $this->agent);

        $this->assertFalse($result['ok']);
        $this->assertSame('lead_already_associated', $result['error_code'] ?? null);
        $this->assertStringContainsString($sector === 1 ? '/proposta/revisao/proposta/seguros/'.$proposal->id : '/processos/detalhe/'.$proposal->detailKey(), json_decode($result['content'], true)['error']);
        $this->assertSame($proposal->id, $lead->fresh()->proposal_id);
        $this->assertSame(1, Proposal::count());
    }

    #[DataProvider('linkedDiagnosticTurns')]
    public function test_linked_lead_diagnostics_do_not_send_or_persist_private_bytes(int $sector, bool $stream): void
    {
        [$proposal, $lead] = $this->linkedDiagnosticLead($sector);
        config(['services.mida.enabled' => true]);
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => json_encode(['Consultant']), 'type' => 'json']);
        $provider = (new MidaFakeProvider)->willCallTool('convert_lead', ['lead_id' => $lead->id, 'dry_run' => true])->willAnswer('Consulte a área de leads.');
        $this->app->instance(MidaProvider::class, $provider);
        $chat = MidaConversation::create(['user_id' => $this->agent->id, 'title' => 'Nova conversa']);
        $service = app(MidaChatService::class);
        if ($stream) {
            $service->stream($chat, $this->agent, 'Confirma a conversão pedida.', static function (): void {});
        } else {
            $service->send($chat, $this->agent, 'Confirma a conversão pedida.');
        }

        $this->assertCount(2, $provider->requests);
        $toolMessages = $provider->messagesWithRole('tool', 1);
        $this->assertCount(1, $toolMessages);
        $this->assertSame('Não foi possível converter a lead. Consulte a área de leads na plataforma.', json_decode($toolMessages[0]['content'], true)['error']);
        foreach ([json_encode($provider->requests, JSON_UNESCAPED_SLASHES), json_encode(DB::table('mida_messages')->get(), JSON_UNESCAPED_SLASHES)] as $bytes) {
            foreach ([(string) $proposal->id, 'SYNTHETIC_PRIVATE_DIAGNOSTIC_NAME', '/proposta/revisao/proposta/seguros/'.$proposal->id, '/processos/detalhe/'.$proposal->detailKey()] as $private) {
                $this->assertStringNotContainsString($private, $bytes);
            }
        }

        app(\App\Services\Mida\MidaFragmentStore::class)->lifecycleConnection()->table('mida_process_lifecycles')->updateOrInsert(['proposal_id' => $proposal->id], ['version' => 2, 'revoked' => true, 'created_at' => now(), 'updated_at' => now()]);
        $next = (new MidaFakeProvider)->willAnswer('Resposta geral.');
        $this->app->instance(MidaProvider::class, $next);
        app(MidaChatService::class)->send($chat, $this->agent, 'Explica a resposta anterior.');
        $this->assertStringNotContainsString((string) $proposal->id, json_encode($next->requests));
    }

    #[DataProvider('linkedDiagnosticSectors')]
    public function test_linked_lead_diagnostic_does_not_bypass_ownership_or_withdrawal(int $sector): void
    {
        [$proposal, $lead] = $this->linkedDiagnosticLead($sector);
        $args = ['lead_id' => $lead->id, 'dry_run' => true];
        $foreign = $this->registry()->execute('convert_lead', $args, $this->otherAgent);
        $this->assertFalse($foreign['ok']);
        $this->assertArrayNotHasKey('error_code', $foreign);
        $this->assertStringNotContainsString((string) $proposal->id, $foreign['content']);
        app(\App\Services\Mida\MidaFragmentStore::class)->lifecycleConnection()->table('mida_process_lifecycles')->updateOrInsert(['proposal_id' => $proposal->id], ['version' => 2, 'revoked' => true, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([$this->registry()->execute('convert_lead', $args, $this->agent), $this->registry()->executeForChat('convert_lead', $args, $this->agent)] as $revoked) {
            $this->assertFalse($revoked['ok']);
            $this->assertArrayNotHasKey('error_code', $revoked);
            $this->assertStringNotContainsString((string) $proposal->id, $revoked['content']);
        }
        $this->assertSame($proposal->id, $lead->fresh()->proposal_id);
    }

    public function test_linked_insurance_diagnostic_does_not_convert_after_its_association_changes(): void
    {
        [$proposal, $lead] = $this->linkedDiagnosticLead(1);
        $this->actingAs($this->agent);
        $changed = false;
        DB::listen(function ($query) use ($lead, &$changed): void {
            if (! $changed && str_contains($query->sql, 'leads')
                && str_contains($query->sql, 'business_sector_id') && str_contains($query->sql, 'exists')) {
                $changed = true;
                Lead::whereKey($lead->id)->update(['proposal_id' => null]);
            }
        });

        $result = $this->registry()->execute('convert_lead', ['lead_id' => $lead->id, 'dry_run' => false], $this->agent);

        $this->assertTrue($changed);
        $this->assertFalse($result['ok']);
        $this->assertArrayNotHasKey('error_code', $result);
        $this->assertSame(1, Proposal::count());
        $this->assertSame(0, FundingProposal::count());
        $this->assertNull($lead->fresh()->proposal_id);
    }

    // -------------------------------------------------- SEGUROS (start_insurance_proposal) --

    /**
     * The insurance wizard is stateful and its last steps depend on a live Real Vida simulation,
     * so this tool cannot post a finished proposal the way create_credit_process does. What it CAN
     * do — and what these tests pin — is collect the client in chat and seed the wizard session so
     * the user lands on the simulation step with the data already in.
     */
    public function test_start_insurance_proposal_asks_for_what_it_still_needs(): void
    {
        $this->insuranceType();

        [$ok, $data] = $this->runTool('start_insurance_proposal', ['dry_run' => true], $this->agent);

        $this->assertTrue($ok);
        $this->assertSame('missing_fields', $data['status']);
        $fields = array_column($data['missing_fields'], 'field');
        $this->assertContains('insurance_type', $fields);
        $this->assertContains('name', $fields);
        $this->assertContains('taxpayer_number', $fields);
    }

    public function test_start_insurance_proposal_previews_before_touching_the_session(): void
    {
        $this->insuranceType();

        [$ok, $data] = $this->runTool('start_insurance_proposal', $this->insuranceArgs(['dry_run' => true]), $this->agent);

        $this->assertTrue($ok);
        $this->assertTrue($data['dry_run']);
        $this->assertSame('start_insurance_proposal', $data['tool']);
        $this->assertSame('Vida', $data['preview']['tipo_de_seguro']);
        // A dry run must not seed the wizard.
        $this->assertNull(session('proposal'));
    }

    public function test_start_insurance_proposal_seeds_the_wizard_at_the_simulation_step(): void
    {
        $type = $this->insuranceType();

        [$ok, $data] = $this->runTool('start_insurance_proposal', $this->insuranceArgs(['dry_run' => false]), $this->agent);

        $this->assertTrue($ok, json_encode($data));
        $this->assertTrue($data['success']);

        $steps = session('proposal')['steps'];
        $this->assertSame(1, $steps['proposal.business-sector']['business_sector']);
        $this->assertSame($type->id, $steps['proposal.insurance-type']['insurance']);
        $this->assertTrue($steps['proposal.policyholder-question']['is_first_insured']);
        $this->assertSame('Joana Pinto', $steps['proposal.first-insured-person']['name']);
        $this->assertSame('123456789', $steps['proposal.first-insured-person']['taxpayer_number']);
        // The email is normalised on the way in, like the rest of the platform does.
        $this->assertSame('joana@exemplo.pt', $steps['proposal.first-insured-person']['email']);
    }

    public function test_start_insurance_proposal_rejects_an_unknown_insurance_type(): void
    {
        $this->insuranceType();

        [$ok, $data] = $this->runTool(
            'start_insurance_proposal',
            $this->insuranceArgs(['dry_run' => false, 'insurance_type' => 'Nave Espacial']),
            $this->agent
        );

        $this->assertTrue($ok);
        $this->assertSame('invalid_fields', $data['status']);
        $this->assertNull(session('proposal'));
    }

    /**
     * LF-100939 — DEV round 8 (conv 1003, 1019, 1027, 1035): «Vida Habitação» was refused while the
     * list Mida then showed said «Seguro de Vida Habitação». A name that means exactly one type is
     * that type; one that fits two is still asked.
     */
    public function test_start_insurance_proposal_accepts_the_name_without_seguro_de_and_asks_when_two_fit(): void
    {
        $habitacao = $this->insuranceType('Seguro de Vida Habitação');
        $this->insuranceType('Seguro de Vida Pleno');
        $this->insuranceType('Seguro de Saúde e Hospitalização');

        foreach (['Vida Habitação', 'vida habitacao', 'Seguro Vida Habitação', 'seguro de vida habitação'] as $asked) {
            [$ok, $data] = $this->runTool('start_insurance_proposal', $this->insuranceArgs(['dry_run' => true, 'insurance_type' => $asked]), $this->agent);
            $this->assertTrue($ok, $asked.': '.json_encode($data));
            $this->assertSame($habitacao->name, $data['preview']['tipo_de_seguro'], $asked);
        }

        [$ok, $data] = $this->runTool('start_insurance_proposal', $this->insuranceArgs(['dry_run' => true, 'insurance_type' => 'Saúde']), $this->agent);
        $this->assertSame('Seguro de Saúde e Hospitalização', $data['preview']['tipo_de_seguro'] ?? null, json_encode($data));

        // «Vida» fits two types: never guessed.
        [$ok, $data] = $this->runTool('start_insurance_proposal', $this->insuranceArgs(['dry_run' => true, 'insurance_type' => 'Vida']), $this->agent);
        $this->assertSame('invalid_fields', $data['status'] ?? null, json_encode($data));
        // A word inside another word is not a match («Hab» is not «Habitação»).
        [$ok, $data] = $this->runTool('start_insurance_proposal', $this->insuranceArgs(['dry_run' => true, 'insurance_type' => 'Hab']), $this->agent);
        $this->assertSame('invalid_fields', $data['status'] ?? null, json_encode($data));
        $this->assertNull(session('proposal'));
    }

    /** InsuranceType is not mass-assignable, so build it explicitly rather than loosen the model. */
    private function insuranceType(string $name = 'Vida'): \App\Models\InsuranceType
    {
        $existing = \App\Models\InsuranceType::firstWhere('name', $name);
        if ($existing) {
            return $existing;
        }

        // insurance_types has NOT NULL business_sector_id / slug / rv_code, all unique.
        // setUp() already seeded the sectors, so reuse the one that is there rather than insert a
        // second "Seguros" over its unique name.
        $sectorId = \App\Models\BusinessSector::where('slug', 'insurances')->value('id')
            ?? \App\Models\BusinessSector::where('name', 'Seguros')->value('id');

        $type = new \App\Models\InsuranceType();
        $type->forceFill([
            'business_sector_id' => $sectorId,
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name),
            'rv_code' => 'T' . mb_substr(md5($name), 0, 6),
        ]);
        $type->save();

        return $type;
    }

    /** @param array<string, mixed> $extra */
    private function insuranceArgs(array $extra = []): array
    {
        return array_merge([
            'insurance_type' => 'Vida',
            'policyholder_is_insured' => true,
            'name' => 'Joana Pinto',
            'birth_date' => '1990-04-12',
            'email' => 'Joana@Exemplo.pt',
            'phone_number' => '+351912345678',
            'taxpayer_number' => '123456789',
        ], $extra);
    }
}
