<?php

namespace Tests\Feature;

use App\Imports\RealVidaPaymentWriter;
use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\PolicyReactivationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100262 — every reactivation leaves a 'reactivated' row in
 * policy_status_histories, dated by the BUSINESS date (the day the policy
 * became active again), so «Recuperados» on the dashboards counts it in the
 * right month. Registration time lives in created_at.
 */
class PolicyReactivationHistoryTest extends TestCase
{
    use RefreshDatabase;

    private InsuranceType $type;
    private PolicyStatus $active;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant', 'SuperAdmin'] as $name) {
            Role::findOrCreate($name, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        foreach ([
            [1, 'insurance-approved', 'Aprovada'],
            [1, 'insurance-pending-validation', 'Pendente de Validação'],
            [1, 'insurance-refused', 'Recusada'],
        ] as [$sector, $slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => $sector])->save();
            }
        }
        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        // Registration (import / click) happens on 4 Oct; the business events are in Aug/Sep.
        $this->travelTo(Carbon::create(2026, 10, 4, 10, 0, 0));
    }

    private function cancelledPolicy(string $number): Policy
    {
        $owner = User::factory()->create(['can_access_insurance' => true]);
        $owner->assignRole('Consultant');
        $policy = Policy::create([
            'number' => $number,
            'start_date' => '2025-01-10',
            'cancel_date' => '2026-07-01',
            'cancellation_cycle_year' => 2026,
            'cancellation_cycle_month' => 7,
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
        ]);
        PolicyStatusHistory::create([
            'policy_id' => $policy->id, 'status' => 'cancelled', 'effective_date' => '2026-07-01',
        ]);

        return $policy;
    }

    private function receipt(Policy $policy, string $number, array $extra): array
    {
        return array_merge([
            'policy_id' => $policy->id,
            'receipt_number' => $number,
            'period_from' => '2026-08-01',
            'period_to' => '2026-08-31',
        ], $extra);
    }

    private function importAnnulledReceipt(Policy $policy): void
    {
        $stats = [];
        (new RealVidaPaymentWriter(10, 2026))->applyPayment(
            $policy->fresh(),
            $this->receipt($policy, 'R-ANNULLED-' . $policy->id, ['payment_status' => 'cancelled', 'due_date' => '2026-08-05']),
            true,
            $stats,
        );
    }

    /** Real Vida import of an annulled receipt, while a live (paid) one exists. */
    private function importLiftingCancellation(Policy $policy): void
    {
        PolicyPayment::create($this->receipt($policy, 'R-LIVE-' . $policy->id, [
            'payment_status' => 'paid', 'due_date' => '2026-09-01', 'payment_date' => '2026-09-12',
        ]));
        $this->importAnnulledReceipt($policy);
    }

    private function reactivatedRows(Policy $policy)
    {
        return PolicyStatusHistory::where('policy_id', $policy->id)->where('status', 'reactivated')->get();
    }

    public function test_real_vida_import_lifting_a_cancellation_writes_a_reactivated_row_dated_by_the_payment(): void
    {
        $policy = $this->cancelledPolicy('07/910001');

        $this->importLiftingCancellation($policy);

        $this->assertNull($policy->fresh()->cancel_date);
        $rows = $this->reactivatedRows($policy);
        $this->assertCount(1, $rows);
        // Business date = payment_date of the live receipt (12 Sep), not the import day (4 Oct).
        $this->assertSame('2026-09-12', $rows[0]->effective_date->toDateString());
        $this->assertSame('2026-10-04', $rows[0]->created_at->toDateString());
    }

    public function test_reimporting_the_same_file_writes_no_second_reactivated_row(): void
    {
        $policy = $this->cancelledPolicy('07/910002');
        $this->importLiftingCancellation($policy);

        $this->importAnnulledReceipt($policy);

        $this->assertCount(1, $this->reactivatedRows($policy));
    }

    public function test_a_cancellation_that_is_not_lifted_writes_no_reactivated_row(): void
    {
        $policy = $this->cancelledPolicy('07/910003');

        $this->importAnnulledReceipt($policy);

        $this->assertNotNull($policy->fresh()->cancel_date);
        $this->assertCount(0, $this->reactivatedRows($policy));
    }

    public function test_service_dates_the_row_by_the_business_date_and_keeps_registration_in_created_at(): void
    {
        $policy = $this->cancelledPolicy('07/910004');

        app(PolicyReactivationService::class)->reactivate($policy, null, 'teste', Carbon::create(2026, 9, 3));

        $row = $this->reactivatedRows($policy)->sole();
        $this->assertSame('2026-09-03', $row->effective_date->toDateString());
        $this->assertSame('2026-10-04', $row->created_at->toDateString());
    }

    public function test_service_without_a_known_business_date_uses_today(): void
    {
        $policy = $this->cancelledPolicy('07/910005');

        app(PolicyReactivationService::class)->reactivate($policy, null, 'teste');

        $this->assertSame('2026-10-04', $this->reactivatedRows($policy)->sole()->effective_date->toDateString());
    }

    public function test_dashboard_recuperados_counts_both_paths_in_the_business_month(): void
    {
        $viaImport = $this->cancelledPolicy('07/910006');
        $this->importLiftingCancellation($viaImport); // business date 12 Sep
        $viaService = $this->cancelledPolicy('07/910007');
        app(PolicyReactivationService::class)->reactivate($viaService, null, 'teste', Carbon::create(2026, 8, 20));

        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');

        // Registered on 4 Oct, but the recoveries belong to Aug and Sep — not October.
        $this->actingAs($ceo)->get(route('dashboard.analyse'))->assertInertia(fn (Assert $page) => $page
            ->where('resultados.dash.recuperados', [0, 0, 0, 0, 0, 0, 0, 1, 1, 0, 0, 0])
        );
    }
}
