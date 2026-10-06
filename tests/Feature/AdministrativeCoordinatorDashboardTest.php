<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1375 — the Coordenadora Administrativa's dashboard after the decisions
 * of 20/09/2026, each number pinned to its definition
 * (docs/dashboards/administrativa.md):
 *
 *  1. no «Pessoal» — /painel lands on Análise;
 *  3. «Produção» is company-wide and shows both sectors;
 *  4. «Contratos» counts active people per job title, not policies;
 *  5. no «Emissões na Real Vida» figures shipped to her;
 *  6. no «Cobranças» — the route sends her home (as does the old Equipa one).
 *
 * As in ConsultantDashboardNumbersTest, every fixture carries the neighbour
 * that must NOT count (archived account, cancelled policy, last year's
 * deed, a new policy under «Recuperados»).
 */
class AdministrativeCoordinatorDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $ceo;
    private InsuranceType $type;
    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'AdministrativeCoordinator' => 'Coordenador(a) Administrativo(a)',
            'CEO' => 'CEO',
            'Consultant' => 'Consultor(a)',
            'TeamDirector' => 'Diretor(a) de Equipa',
            'Inactive' => 'Inativo(a)',
            'SuperAdmin' => 'Super Admin',
        ] as $name => $label) {
            $role = Role::findOrCreate($name, 'web');
            $role->forceFill(['display_name' => $label])->save();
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

        $this->admin = $this->person('Coordenadora Teste', 'AdministrativeCoordinator');
        $this->ceo = $this->person('CEO Teste', 'CEO');
    }

    private function person(string $name, string $role): User
    {
        $user = User::factory()->create(['name' => $name, 'can_access_insurance' => true]);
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

    private function funding(User $owner, string $deedDate, float $amount): Funding
    {
        static $n = 0;

        $process = Proposal::factory()->credit()->stage('Escriturado')->create([
            'creator_id' => $owner->id,
        ]);

        return Funding::create([
            'number' => 'LFS.01.' . str_pad((string) ++$n, 3, '0', STR_PAD_LEFT),
            'deed_date' => $deedDate,
            'deed_amount' => $amount,
            'user_id' => $owner->id,
            'proposal_id' => $process->id,
        ]);
    }

    private function money(float $expected): \Closure
    {
        return fn ($actual) => abs((float) $actual - $expected) < 0.005;
    }

    // -------------------------------------------------------------------
    // 1. Sem Pessoal
    // -------------------------------------------------------------------

    public function test_painel_lands_on_analise_and_never_renders_pessoal(): void
    {
        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertRedirect(route('dashboard.analyse'));
    }

    // -------------------------------------------------------------------
    // 4. Contratos = pessoas da empresa por cargo
    // -------------------------------------------------------------------

    public function test_contracts_count_active_people_per_job_title(): void
    {
        $this->person('Consultora Um', 'Consultant');
        $this->person('Consultor Dois', 'Consultant');
        $this->person('Diretora', 'TeamDirector');
        // Archived: never a job title, never in the active total.
        $this->person('Antigo Colaborador', 'Inactive');
        // The technical account is not one of the company's people.
        $this->person('Outsmartis', 'SuperAdmin');
        // Policies must not leak into a headcount.
        $this->policy($this->ceo, now()->toDateString());

        $this->actingAs($this->admin)->get(route('dashboard.contracts'))->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/Index')
            ->where('role', 'AdministrativeCoordinator')
            ->where('reference', 'contracts')
            // Ordered by hierarchy (StaffController::ROLE_RANKS), labelled in pt-PT.
            ->where('resultados.staff.by_role', [
                ['role' => 'CEO', 'label' => 'CEO', 'value' => 1],
                ['role' => 'AdministrativeCoordinator', 'label' => 'Coordenador(a) Administrativo(a)', 'value' => 1],
                ['role' => 'TeamDirector', 'label' => 'Diretor(a) de Equipa', 'value' => 1],
                ['role' => 'Consultant', 'label' => 'Consultor(a)', 'value' => 2],
            ])
            ->where('resultados.staff.active', 5)
            ->where('resultados.staff.archived', 1)
            ->missing('resultados.porcargo')
            ->missing('resultados.mediadores')
            ->missing('resultados.emissoes')
        );

        // The CEO's Contratos tab is untouched: still policies.
        //
        // (Dual-role accounts have their own test below — LF-313 is about
        // giving people two roles, and the three numbers must agree then.)
        $this->actingAs($this->ceo)->get(route('dashboard.contracts'))->assertInertia(fn (Assert $page) => $page
            ->where('reference', 'contracts')
            ->has('resultados.porcargo', 3)
            ->missing('resultados.staff')
        );
    }

    public function test_the_three_staff_numbers_use_one_rule_for_dual_role_accounts(): void
    {
        // Archived while still carrying a job title — the shape LF-313 makes
        // possible. Before the fix this account was counted in the Consultor
        // card AND in Arquivados, while missing from «Pessoal ativo», so the
        // cards no longer added up to the total.
        $archivedConsultant = $this->person('Saiu Mas Tinha Cargo', 'Consultant');
        $archivedConsultant->assignRole('Inactive');

        // Two live job titles: counts once in the total, once in each card.
        $both = $this->person('Acumula Dois Cargos', 'Consultant');
        $both->assignRole('TeamDirector');

        $this->actingAs($this->admin)->get(route('dashboard.contracts'))->assertInertia(fn (Assert $page) => $page
            ->where('resultados.staff.by_role', [
                ['role' => 'CEO', 'label' => 'CEO', 'value' => 1],
                ['role' => 'AdministrativeCoordinator', 'label' => 'Coordenador(a) Administrativo(a)', 'value' => 1],
                ['role' => 'TeamDirector', 'label' => 'Diretor(a) de Equipa', 'value' => 1],
                ['role' => 'Consultant', 'label' => 'Consultor(a)', 'value' => 1],
            ])
            // admin + ceo + the dual-title person: the archived one is out of
            // every card and of the total, counted only under «Arquivados».
            ->where('resultados.staff.active', 3)
            ->where('resultados.staff.archived', 1)
        );
    }

    // -------------------------------------------------------------------
    // 3. Produção total = seguros + financiamentos, toda a empresa
    // -------------------------------------------------------------------

    public function test_production_is_company_wide_and_carries_both_sectors(): void
    {
        $a = $this->person('Consultora A', 'Consultant');
        $b = $this->person('Consultor B', 'Consultant');
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();

        $this->policy($a, $thisMonth, null, 100);
        $this->policy($b, $thisMonth, null, 250);
        // Cancelled: out of the net production of the month it started in.
        $this->policy($b, $thisMonth, now()->toDateString(), 999);
        // Somebody else's deed still counts — the tab is the whole company.
        $this->funding($a, $thisMonth, 150000);
        // Last year's deed is outside the chart's year.
        $this->funding($b, now()->subYear()->toDateString(), 99000);

        $this->actingAs($this->admin)->get(route('dashboard.production'))->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/Index')
            ->where('role', 'AdministrativeCoordinator')
            ->where('reference', 'production')
            ->where('resultados.production.insurance.yearly.' . (now()->month - 1), $this->money(350.0))
            ->where('resultados.production.funding.yearly.' . (now()->month - 1), $this->money(150000.0))
            ->where('resultados.production.funding.yearly', fn ($months) => abs(array_sum($months->all()) - 150000.0) < 0.005)
            ->where('resultados.production.insurance.monthly.3', $this->money(350.0))
            ->where('resultados.production.funding.monthly.3', $this->money(150000.0))
            ->where('resultados.selected_user', null)
        );
    }

    // -------------------------------------------------------------------
    // 2. Análise: cancelados por cancel_date, recuperados = reativações,
    //    semanas que cobrem o mês inteiro, sem Emissões para este papel
    // -------------------------------------------------------------------

    public function test_analise_counts_cancellations_recoveries_and_the_last_days_of_the_month(): void
    {
        // A fixed day so "this month" has a known shape: 21 September 2026,
        // a 30-day month whose last days (29–30) used to fall in no week.
        $this->travelTo(Carbon::create(2026, 9, 21, 12, 0, 0));
        $c = $this->person('Consultora C', 'Consultant');

        // Cancelled on the 30th: month 9, 4th block (22–30).
        $this->policy($c, '2026-01-10', '2026-09-30');
        // Cancelled in February: month 2 only.
        $this->policy($c, '2025-06-01', '2026-02-14');
        // New policies, never cancelled: NOT recoveries. Deliberately placed
        // where the OLD definition (every non-cancelled policy by its start
        // month) would show up and the new one must not: day 17 is the 3rd
        // block of September, and April has no reactivation at all. With
        // both in block 1 / month 9 the assertions below passed under either
        // definition — the fixture proved nothing (found in review).
        $this->policy($c, '2026-09-17');
        $this->policy($c, '2026-04-10');
        // Reactivated on the 3rd: the only recovery, 1st block (1–7).
        $recovered = $this->policy($c, '2025-03-01');
        PolicyStatusHistory::create([
            'policy_id' => $recovered->id,
            'status' => 'reactivated',
            'effective_date' => '2026-09-03',
        ]);
        // Last year's reactivation is outside the chart's year.
        PolicyStatusHistory::create([
            'policy_id' => $recovered->id,
            'status' => 'reactivated',
            'effective_date' => '2025-09-03',
        ]);

        $this->actingAs($this->admin)->get(route('dashboard.analyse'))->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/Index')
            ->where('reference', 'analyse')
            ->where('resultados.dash.cancelados', [0, 1, 0, 0, 0, 0, 0, 0, 1, 0, 0, 0])
            ->where('resultados.dash.recuperados', [0, 0, 0, 0, 0, 0, 0, 0, 1, 0, 0, 0])
            ->where('resultados.weeks.cancelados', [0, 0, 0, 1])
            ->where('resultados.weeks.recuperados', [1, 0, 0, 0])
            // 5. Emissões na Real Vida stay with the CEO.
            ->where('resultados.bignumbers', [])
        );

        $this->actingAs($this->ceo)->get(route('dashboard.analyse'))->assertInertia(fn (Assert $page) => $page
            ->has('resultados.bignumbers', 3)
            ->where('resultados.weeks.cancelados', [0, 0, 0, 1])
        );
    }

    // -------------------------------------------------------------------
    // 6. Sem Cobranças (e sem a antiga Equipa)
    // -------------------------------------------------------------------

    public function test_removed_areas_send_the_administrativa_home(): void
    {
        // Cobranças (decision 6), the old Equipa tab (decision 3 moved her
        // Produção to the company-wide one) and Pagamentos — which answered
        // 200 with nothing but the tab bar and a payload of zeros.
        foreach (['dashboard.charges', 'dashboard.team', 'dashboard.payments'] as $route) {
            $this->actingAs($this->admin)
                ->get(route($route))
                ->assertRedirect(route('dashboard'), "{$route} must send this role home");
        }

        // Still there for the CEO.
        $this->actingAs($this->ceo)
            ->get(route('dashboard.charges'))
            ->assertInertia(fn (Assert $page) => $page->where('reference', 'charges'));

        $this->actingAs($this->ceo)
            ->get(route('dashboard.payments'))
            ->assertInertia(fn (Assert $page) => $page->where('reference', 'payments'));
    }
}
