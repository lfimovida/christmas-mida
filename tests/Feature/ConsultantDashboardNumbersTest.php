<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\InsuranceType;
use App\Models\Lead;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\RvsSnapshotReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1390 — every number on the consultant dashboard, pinned to its
 * definition (docs/dashboards/consultor.md).
 *
 * Each test plants the smallest fixture that separates "counted" from "not
 * counted" for one block — the neighbour that must NOT count is always there
 * (another consultant's row, a cancelled row, last year's row), because a
 * fixture with only countable rows cannot tell a filter from no filter.
 */
class ConsultantDashboardNumbersTest extends TestCase
{
    use RefreshDatabase;

    private User $consultant;
    private User $other;
    private InsuranceType $type;
    private PolicyStatus $active;
    private PolicyStatus $cancelled;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');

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
            [1, 'insurance-pending-generic', 'Pendente por Motivos Genéricos'],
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

        $this->consultant = $this->consultant('Consultora Teste');
        $this->other = $this->consultant('Outro Consultor');
    }

    private function consultant(string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'can_access_insurance' => true]);
        $user->assignRole('Consultant');

        return $user;
    }

    private function policy(User $owner, string $start, ?string $cancel = null, float $api = 100, ?PolicyStatus $status = null): Policy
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
            'policy_status_id' => ($status ?? $this->active)->id,
            'user_id' => $owner->id,
        ]);
    }

    private function statusId(string $slug): int
    {
        return ProposalStatus::where('slug', $slug)->value('id');
    }

    private function creditProcess(string $stage, array $attributes = []): Proposal
    {
        return Proposal::factory()->credit()->stage($stage)->create(array_merge([
            'creator_id' => $this->consultant->id,
        ], $attributes));
    }

    private function dashboard(array $query = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->consultant)->get(route('dashboard', $query));
    }

    /**
     * Money travels as "1234.5600" (SUM() string), 150000 (json int) or 33.5 —
     * one value, three shapes. Compared as a float, to the cent.
     */
    private function money(float $expected): \Closure
    {
        return fn ($actual) => abs((float) $actual - $expected) < 0.005;
    }

    // -------------------------------------------------------------------
    // Apólices + Carteira pessoal + Produção · Seguros
    // -------------------------------------------------------------------

    public function test_policy_counters_follow_cancel_date_and_the_period(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3)->toDateString();
        $lastYear = now()->subYear()->startOfMonth()->toDateString();

        $this->policy($this->consultant, $thisMonth, null, 100);
        $this->policy($this->consultant, $thisMonth, null, 250);
        // The Real Vida import shape: status still "Ativa", only cancel_date
        // written. Must read as cancelled everywhere.
        $this->policy($this->consultant, $lastYear, $thisMonth, 999);
        // Started last year, still active: out of the month, in "Desde sempre".
        $this->policy($this->consultant, $lastYear, null, 50);
        // Somebody else's — never counted.
        $this->policy($this->other, $thisMonth, null, 5000);

        $this->dashboard()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/Index')
            ->where('role', 'Consultant')
            ->where('reference', 'people')
            ->where('resultados.policies.aprovadas', 2)
            ->where('resultados.policies.canceladas', 1)
            // API bar: every non-cancelled policy, all time (no unlock_start_date here).
            ->where('resultados.api.current', $this->money(400.0))
            ->where('resultados.api.max', 20000)
            ->where('resultados.production.insurance.yearly.' . (now()->month - 1), $this->money(350.0))
        );

        $this->dashboard(['period' => 'all'])->assertInertia(fn (Assert $page) => $page
            ->where('resultados.policies.aprovadas', 3)
            ->where('resultados.policies.canceladas', 1)
        );
    }

    public function test_wallet_bar_starts_counting_at_the_unlock_start_date(): void
    {
        $this->consultant->forceFill(['unlock_start_date' => '2025-10-18'])->save();

        $this->policy($this->consultant, '2025-01-10', null, 1000); // before the window
        $this->policy($this->consultant, '2025-10-18', null, 300);  // on the day
        $this->policy($this->consultant, '2026-02-01', null, 200);

        $this->dashboard()->assertInertia(fn (Assert $page) => $page
            ->where('resultados.api.current', $this->money(500.0))
        );
    }

    public function test_mida_reports_the_same_wallet_value_as_the_dashboard_bar(): void
    {
        // LF-1860 — a Mida somava todas as apólices (sem a unlock_start_date) e
        // tirava as de pagamento 'cancelled'; o dashboard e o desbloqueio
        // (ConsultantWalletUnlock) usam visiblePolicies() sem esse filtro.
        $this->consultant->forceFill(['unlock_start_date' => '2025-10-18'])->save();
        $this->policy($this->consultant, '2025-01-10', null, 1000);  // antes da janela
        $this->policy($this->consultant, '2025-10-18', null, 300);
        $this->policy($this->consultant, '2026-02-01', null, 200)->forceFill(['current_payment_status' => 'cancelled'])->save();
        $this->policy($this->consultant, '2026-02-02', '2026-03-01', 50); // anulada

        $bar = null;
        $this->dashboard()->assertInertia(function (Assert $page) use (&$bar) {
            $bar = (float) $page->toArray()['props']['resultados']['api']['current'];
        });
        $this->assertEqualsWithDelta(500.0, $bar, 0.005, 'âncora: a barra do dashboard');

        $result = app(\App\Services\Mida\MidaToolRegistry::class)->execute('get_wallet_status', [], $this->consultant);
        $this->assertTrue($result['ok'], $result['content']);
        $this->assertEqualsWithDelta($bar, json_decode($result['content'], true)['personal']['wallet_value'], 0.005, 'a Mida diz o valor da barra');
    }

    // -------------------------------------------------------------------
    // Propostas (seguros)
    // -------------------------------------------------------------------

    public function test_insurance_proposal_counters_use_the_six_pending_statuses_and_the_creator(): void
    {
        $make = fn (string $slug, User $creator) => Proposal::factory()->insurance()->create([
            'creator_id' => $creator->id,
            'proposal_status_id' => $this->statusId($slug),
        ]);

        $make('insurance-refused', $this->consultant);
        $make('insurance-pending-validation', $this->consultant);
        $make('insurance-pending-generic', $this->consultant);
        $make('insurance-approved', $this->consultant);      // became a policy: not a proposal counter
        $make('insurance-pending-validation', $this->other); // not hers

        $this->dashboard()->assertInertia(fn (Assert $page) => $page
            ->where('resultados.proposals_insurance.negadas', 1)
            ->where('resultados.proposals_insurance.pendentes', 2)
        );
    }

    // -------------------------------------------------------------------
    // Escrituras + Intermediação + Meta + Produção · Financiamentos
    // -------------------------------------------------------------------

    public function test_credit_counters_read_the_stage_and_the_responsible_person(): void
    {
        $thisMonth = now()->startOfMonth()->addDays(3);

        // Deeded AND registered by the Direção Financeira (a Funding row).
        $registered = $this->creditProcess('Escriturado', ['escriturado_at' => $thisMonth]);
        Funding::create([
            'number' => 'LFS.01.001',
            'deed_date' => $thisMonth->toDateString(),
            'deed_amount' => 150000,
            'user_id' => $this->consultant->id,
            'proposal_id' => $registered->id,
        ]);
        // Deeded, not yet registered.
        $this->creditProcess('Escriturado', ['escriturado_at' => $thisMonth]);
        $this->creditProcess('Escrituras Agendada');
        $this->creditProcess('Descontinuado');
        $this->creditProcess('Cancelado');
        $this->creditProcess('Recusado RGPD');
        $this->creditProcess('Simulação banco');
        // Submitted by her but handed to someone else: theirs, not hers.
        $this->creditProcess('Descontinuado', ['assigned_id' => $this->other->id]);
        // Submitted by someone else but she is Responsável: hers.
        $this->creditProcess('Cancelado', ['creator_id' => $this->other->id, 'assigned_id' => $this->consultant->id]);

        // A year-old deed: in the all-time counters, out of the 12-month bar.
        // NoOverflow: on 29/02 subYear() would land on 01/03 of last year,
        // which is inside the window (FundingTargetRollingWindowTest).
        Funding::create([
            'number' => 'LFS.01.002',
            'deed_date' => now()->subYearNoOverflow()->toDateString(),
            'deed_amount' => 99000,
            'user_id' => $this->consultant->id,
            'proposal_id' => null,
        ]);

        $this->dashboard()->assertInertia(fn (Assert $page) => $page
            ->where('resultados.fundings.efetuadas', 1)
            ->where('resultados.fundings.aguardam_registo', 1)
            ->where('resultados.fundings.aguardam_registo_route', null)
            ->where('resultados.fundings.agendadas', 1)
            ->where('resultados.proposals_funding.escriturados', 2)
            ->where('resultados.proposals_funding.descontinuados', 1)
            ->where('resultados.proposals_funding.cancelados', 2)
            ->where('resultados.proposals_funding.recusados_rgpd', 1)
            // Agendada + Simulação banco — "Agendadas" is a subset of these.
            ->where('resultados.proposals_funding.pendentes', 2)
            ->where('resultados.funding.current', $this->money(150000.0))
            ->where('resultados.funding.max', $this->money(375000.0))
            ->where('resultados.production.funding.yearly.' . (now()->month - 1), $this->money(150000.0))
        );

        $this->dashboard(['period' => 'all'])->assertInertia(fn (Assert $page) => $page
            ->where('resultados.fundings.efetuadas', 2)
            ->where('resultados.funding.current', $this->money(150000.0))
        );
    }

    // -------------------------------------------------------------------
    // Leads
    // -------------------------------------------------------------------

    public function test_lead_kpis_are_disjoint_and_scoped_to_the_viewer(): void
    {
        $lead = fn (array $attributes, User $owner) => Lead::create(array_merge([
            'name' => 'Lead teste',
            'interest' => 'seguro',
            'status' => 'novo',
            'owner_id' => $owner->id,
            'assigned_consultant_id' => $owner->id,
        ], $attributes));

        $lead(['status' => 'novo'], $this->consultant);
        $lead(['status' => 'novo', 'attempt_count' => 1, 'first_attempt_at' => now()], $this->consultant);
        $lead(['status' => 'contactado'], $this->consultant);
        $lead(['status' => 'ganho'], $this->consultant);
        $lead(['status' => 'perdido'], $this->consultant);
        $lead(['status' => 'proposta', 'interest' => 'financiamento'], $this->consultant);
        $lead(['status' => 'ganho'], $this->other);
        // Assigned to her by someone else: counted (owner OR assigned).
        $lead(['status' => 'qualificado', 'owner_id' => $this->other->id], $this->consultant);

        $this->actingAs($this->consultant)->get(route('dashboard.leads'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reference', 'leads')
                ->where('resultados.kpis.total', 7)
                ->where('resultados.kpis.novas', 1)
                ->where('resultados.kpis.tratamento', 4)
                ->where('resultados.kpis.convertidas', 1)
                ->where('resultados.kpis.perdido', 1)
                ->where('resultados.kpis.conversion_rate', 14.3)
                ->where('resultados.scope_label', 'Apenas as tuas leads')
            );

        $this->actingAs($this->consultant)->get(route('dashboard.leads', ['interest' => 'financiamento']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.kpis.total', 1)
                ->where('resultados.kpis.tratamento', 1)
            );
    }

    // -------------------------------------------------------------------
    // Cobranças
    // -------------------------------------------------------------------

    public function test_charges_cards_count_the_viewers_receipts_from_the_snapshot(): void
    {
        $receipt = fn (array $attributes) => RvsSnapshotReceipt::create(array_merge([
            'report' => 'overdue',
            'policy_number' => '07/000001',
            'owner_user_id' => $this->consultant->id,
            'holder_name' => 'Titular',
            'premium_total' => 10,
            'due_date' => now()->subDays(45)->toDateString(),
            'days_overdue' => 45,
        ], $attributes));

        // One policy, two overdue receipts: 1 policy / 2 receipts / 30 €,
        // priority by the worst receipt (45 days → média).
        $receipt(['days_overdue' => 45, 'premium_total' => 10]);
        $receipt(['days_overdue' => 5, 'premium_total' => 20]);
        $receipt(['policy_number' => '07/000002', 'days_overdue' => 100, 'premium_total' => 7]);
        $receipt(['report' => 'paid', 'policy_number' => '07/000003', 'days_overdue' => 0, 'premium_total' => 33.5]);
        // Another consultant's, and a receipt nobody could match: invisible here.
        $receipt(['owner_user_id' => $this->other->id, 'policy_number' => '07/000009', 'premium_total' => 500]);
        $receipt(['owner_user_id' => null, 'policy_number' => '07/000010', 'premium_total' => 500]);

        $this->actingAs($this->consultant)->get(route('dashboard.charges'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reference', 'charges')
                ->where('resultados.cards.overdue.policies', 2)
                ->where('resultados.cards.overdue.receipts', 3)
                ->where('resultados.cards.overdue.amount', $this->money(37.0))
                ->where('resultados.cards.paid.policies', 1)
                ->where('resultados.cards.paid.amount', $this->money(33.5))
                ->where('resultados.cards.in_collection.policies', 0)
                ->where('resultados.priorities.very_high', 1)
                ->where('resultados.priorities.medium', 1)
                ->where('resultados.priorities.low', 0)
                ->where('resultados.can_sync', false)
            );
    }

    public function test_charges_tab_is_closed_to_credit_only_accounts(): void
    {
        $this->consultant->forceFill(['can_access_insurance' => false])->save();

        $this->actingAs($this->consultant)->get(route('dashboard.charges'))->assertNotFound();
    }
}
