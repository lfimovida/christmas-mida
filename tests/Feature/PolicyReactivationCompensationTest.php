<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\CommissionToDBConverter;
use App\Services\Commissions\ConsultantCommission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-150 — reactivation devolution/rappel compensation.
 *
 * When a first-year policy is cancelled its clawback is booked as a 'C' row that
 * subtracts from gross. If the policy is later reactivated, the net uncompensated
 * devolution must be credited back once, as an 'R' row that adds to gross — and
 * regenerating a later month must not credit it a second time.
 */
class PolicyReactivationCompensationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Consultant', 'web');
        CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);
    }

    private function makeConsultant(): User
    {
        $user = User::factory()->create();
        $user->assignRole('Consultant');

        return $user;
    }

    private function makeInsuranceType(): InsuranceType
    {
        $sector = BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);

        // A non-rappel slug keeps the bonus reversal at zero so gross equals the
        // devolution reversal exactly.
        return InsuranceType::forceCreate([
            'business_sector_id' => $sector->id,
            'name' => 'Vida Teste',
            'slug' => 'vida-teste',
            'rv_code' => 'VT',
            'acronym' => 'VT',
        ]);
    }

    private function makeReactivatedPolicy(User $user, InsuranceType $type): Policy
    {
        $activeStatus = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        return Policy::create([
            'number' => '07/900001',
            'start_date' => '2026-06-01',
            'cancel_date' => null,
            'is_reactivated' => true,
            'base_api' => 500,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id,
            'policy_status_id' => $activeStatus->id,
            'user_id' => $user->id,
        ]);
    }

    /** Seed a prior-month commission carrying a 'C' devolution row for the policy. */
    private function seedPriorCancelledRow(User $user, Policy $policy, int $month, int $year, float $amount): void
    {
        $status = CommissionStatus::where('slug', 'pending-receipt')->first();

        $commission = Commission::create([
            'month' => $month,
            'year' => $year,
            'user_id' => $user->id,
            'commission_status_id' => $status->id,
            'gross_commission' => -$amount,
            'net_amount' => -$amount,
            'commission_refund_total' => $amount,
        ]);

        CommissionPolicy::create([
            'commission_id' => $commission->id,
            'status' => 'C',
            'type' => 'P',
            'policy_number' => $policy->number,
            'start_date' => $policy->start_date,
            'cancel_date' => '2026-06-20',
            'nif' => $policy->taxpayer_number,
            'insurance_type' => 'VT',
            'payment_splitting' => 'Anual',
            'total_api' => 500,
            'total_commission' => $amount,
            'charged_base_ammount' => 0,
            'base_api' => 500,
            'base_rate' => 0,
            'base_commission' => 0,
            'charged_complementary_ammount' => 0,
            'complementary_api' => 0,
            'complementary_rate' => 0,
            'complementary_commission' => 0,
            'months_paid' => 0,
            'user_id' => $user->id,
        ]);
    }

    public function test_reactivated_policy_emits_reversal_row_that_adds_to_gross(): void
    {
        $user = $this->makeConsultant();
        $type = $this->makeInsuranceType();
        $policy = $this->makeReactivatedPolicy($user, $type);
        $this->seedPriorCancelledRow($user, $policy, 6, 2026, 100.00);

        $summary = (new ConsultantCommission($user, 7, 2026))->calculate();
        CommissionToDBConverter::saveToDatabase($summary, $user->id);

        $julyCommission = Commission::where('user_id', $user->id)->where('month', 7)->where('year', 2026)->first();
        $this->assertNotNull($julyCommission, 'A July commission should be created for the reversal');

        $reversalRow = CommissionPolicy::where('commission_id', $julyCommission->id)
            ->where('status', 'R')
            ->where('policy_number', $policy->number)
            ->first();

        $this->assertNotNull($reversalRow, "An 'R' reversal row must exist");
        $this->assertEqualsWithDelta(100.00, (float) $reversalRow->total_commission, 0.001);
        $this->assertEqualsWithDelta(100.00, (float) $julyCommission->gross_commission, 0.001, 'Gross must include the reversal');
    }

    public function test_reversal_is_not_double_credited_in_a_later_month(): void
    {
        $user = $this->makeConsultant();
        $type = $this->makeInsuranceType();
        $policy = $this->makeReactivatedPolicy($user, $type);
        $this->seedPriorCancelledRow($user, $policy, 6, 2026, 100.00);

        // July: credits the reversal.
        $july = (new ConsultantCommission($user, 7, 2026))->calculate();
        CommissionToDBConverter::saveToDatabase($july, $user->id);

        $julyCommission = Commission::where('user_id', $user->id)->where('month', 7)->where('year', 2026)->first();
        $this->assertNotNull(CommissionPolicy::where('commission_id', $julyCommission->id)->where('status', 'R')->first());

        // August: the July 'R' now offsets the June 'C' → net zero → no second credit.
        $august = (new ConsultantCommission($user, 8, 2026))->calculate();
        CommissionToDBConverter::saveToDatabase($august, $user->id);

        $augustCommission = Commission::where('user_id', $user->id)->where('month', 8)->where('year', 2026)->first();

        if ($augustCommission) {
            $this->assertSame(
                0,
                CommissionPolicy::where('commission_id', $augustCommission->id)->where('status', 'R')->count(),
                'No second reversal row may be emitted'
            );
        } else {
            $this->assertTrue(true, 'No August commission at all also means no double credit');
        }
    }

    public function test_regenerating_the_same_month_does_not_double_credit(): void
    {
        $user = $this->makeConsultant();
        $type = $this->makeInsuranceType();
        $policy = $this->makeReactivatedPolicy($user, $type);
        $this->seedPriorCancelledRow($user, $policy, 6, 2026, 100.00);

        $first = (new ConsultantCommission($user, 7, 2026))->calculate();
        CommissionToDBConverter::saveToDatabase($first, $user->id);

        $second = (new ConsultantCommission($user, 7, 2026))->calculate();
        CommissionToDBConverter::saveToDatabase($second, $user->id);

        $julyCommission = Commission::where('user_id', $user->id)->where('month', 7)->where('year', 2026)->first();

        $this->assertSame(
            1,
            CommissionPolicy::where('commission_id', $julyCommission->id)->where('status', 'R')->count(),
            'Regeneration must delete-and-recreate, not accumulate reversal rows'
        );
        $this->assertEqualsWithDelta(100.00, (float) $julyCommission->gross_commission, 0.001);
    }
}
