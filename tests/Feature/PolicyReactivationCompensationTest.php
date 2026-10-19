<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use App\Models\User;
use App\Services\Commissions\CommissionToDBConverter;
use App\Services\Commissions\ConsultantCommission;
use App\Services\PolicyReactivationService;
use Carbon\Carbon;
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

        $policy = Policy::create([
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

        // The reversal reads the reactivation timeline, so the policy must carry
        // a 'reactivated' history event (a cancel preceding it, for realism).
        PolicyStatusHistory::create([
            'policy_id' => $policy->id,
            'status' => 'cancelled',
            'effective_date' => '2026-06-20',
            'changed_by' => null,
        ]);
        PolicyStatusHistory::create([
            'policy_id' => $policy->id,
            'status' => 'reactivated',
            'effective_date' => '2026-06-25',
            'changed_by' => null,
        ]);

        return $policy;
    }

    /** Seed a prior-month commission carrying a 'C' devolution row for the policy. */
    private function seedPriorCancelledRow(User $user, Policy $policy, int $month, int $year, float $amount, string $cancelDate = '2026-06-20'): void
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
            'cancel_date' => $cancelDate,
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

    /**
     * LF-100434 (revisões A/B do #494): renumerar a apólice depois de o mês da
     * devolução ('C') estar PAGO não pode perder a reversão — o histórico é
     * procurado pelo número actual, por isso o detalhe dos meses pagos tem de
     * seguir o novo número.
     */
    public function test_renumbering_after_the_cancellation_month_is_paid_keeps_the_reversal(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $paid = CommissionStatus::firstWhere('slug', 'paid') ?? CommissionStatus::forceCreate(['name' => 'Pago', 'slug' => 'paid']);
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');

        $user = $this->makeConsultant();
        $policy = $this->makeReactivatedPolicy($user, $this->makeInsuranceType());
        $this->seedPriorCancelledRow($user, $policy, 6, 2026, 100.00);
        Commission::where('user_id', $user->id)->where('month', 6)->update(['commission_status_id' => $paid->id]);

        $this->actingAs($ceo)
            ->patch(route('policy.update', $policy->id), ['number' => '07/900099'])
            ->assertSessionHasNoErrors();
        $this->assertSame('07/900099', $policy->fresh()->number);

        $summary = (new ConsultantCommission($user, 7, 2026))->calculate();
        CommissionToDBConverter::saveToDatabase($summary, $user->id);

        $july = Commission::where('user_id', $user->id)->where('month', 7)->where('year', 2026)->first();
        $this->assertNotNull($july, 'Sem comissão de julho: a reversão perdeu-se com a renumeração.');
        $reversal = CommissionPolicy::where('commission_id', $july->id)->where('status', 'R')->where('policy_number', '07/900099')->first();
        $this->assertNotNull($reversal, "Sem linha 'R' depois de renumerar.");
        $this->assertEqualsWithDelta(100.00, (float) $reversal->total_commission, 0.001);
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

    /**
     * A policy that cancels, reactivates, cancels AGAIN and reactivates again
     * must have BOTH devolutions compensated — driven off the history timeline,
     * not the is_reactivated boolean (which resets to false on each cancel).
     *
     * Same amounts whether each reactivation is dated on its own day or both
     * land on the same day (review E of #540, LOW: the net is of all R).
     *
     * @dataProvider reactivationClocks
     */
    public function test_second_cancel_reactivate_cycle_is_also_compensated(bool $sameDay): void
    {
        $user = $this->makeConsultant();
        $type = $this->makeInsuranceType();
        $activeStatus = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        $policy = Policy::create([
            'number' => '07/900002',
            'start_date' => '2026-04-01',
            'cancel_date' => null,
            'is_reactivated' => false,
            'base_api' => 500,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id,
            'policy_status_id' => $activeStatus->id,
            'user_id' => $user->id,
        ]);

        $service = app(PolicyReactivationService::class);

        // ---- Cycle 1: cancel in May (devolution 100), reactivate, generate June.
        // Each reactivation is dated the day of the action: either the clock
        // follows the story (back on 1 Jun, cancelled again 10 Jul, back on
        // 1 Aug) or both reactivations are dated the same day (1 Aug).
        $this->cancelPolicy($policy, '2026-05-10');
        $this->seedPriorCancelledRow($user, $policy, 5, 2026, 100.00, '2026-05-10');
        $this->travelTo($sameDay ? Carbon::create(2026, 8, 1, 10) : Carbon::create(2026, 6, 1, 10));
        $service->reactivate($policy->fresh(), $user, 'Reativada — teste ciclo 1');

        $june = (new ConsultantCommission($user, 6, 2026))->calculate();
        CommissionToDBConverter::saveToDatabase($june, $user->id);
        $juneCommission = Commission::where('user_id', $user->id)->where('month', 6)->where('year', 2026)->first();
        $this->assertEqualsWithDelta(
            100.00,
            (float) CommissionPolicy::where('commission_id', $juneCommission->id)->where('status', 'R')->sum('total_commission'),
            0.001,
            'First devolution must be reversed in June'
        );

        // The reactivation reset is_reactivated only if there was an 'A' row;
        // regardless, a fresh cancel must clear it so a new cycle can run.
        $this->assertFalse((bool) $policy->fresh()->is_reactivated || $policy->fresh()->cancel_date !== null);

        // ---- Cycle 2: cancel again in July (devolution 80), reactivate, generate Aug.
        $this->cancelPolicy($policy->fresh(), '2026-07-10');
        $this->assertFalse((bool) $policy->fresh()->is_reactivated, 'Re-cancel must reset is_reactivated to false');
        $this->seedPriorCancelledRow($user, $policy, 7, 2026, 80.00, '2026-07-10');
        $this->travelTo(Carbon::create(2026, 8, 1, 10));
        $service->reactivate($policy->fresh(), $user, 'Reativada — teste ciclo 2');

        $august = (new ConsultantCommission($user, 8, 2026))->calculate();
        CommissionToDBConverter::saveToDatabase($august, $user->id);
        $augustCommission = Commission::where('user_id', $user->id)->where('month', 8)->where('year', 2026)->first();

        // Net for August = C(100 + 80) - R(100 from June) = 80.
        $this->assertEqualsWithDelta(
            80.00,
            (float) CommissionPolicy::where('commission_id', $augustCommission->id)->where('status', 'R')->sum('total_commission'),
            0.001,
            'Second devolution must also be reversed'
        );
    }

    public static function reactivationClocks(): array
    {
        return ['each on its own day' => [false], 'both on the same day' => [true]];
    }

    /** Mimic a cancellation: cache columns + a 'cancelled' history row. */
    private function cancelPolicy(Policy $policy, string $onDate): void
    {
        $cancelledStatus = PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);

        $policy->update([
            'cancel_date' => $onDate,
            'is_reactivated' => false,
            'policy_status_id' => $cancelledStatus->id,
        ]);

        PolicyStatusHistory::create([
            'policy_id' => $policy->id,
            'status' => 'cancelled',
            'effective_date' => Carbon::parse($onDate)->toDateString(),
            'changed_by' => null,
        ]);
    }
}
