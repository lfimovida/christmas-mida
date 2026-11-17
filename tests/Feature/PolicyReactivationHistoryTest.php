<?php

namespace Tests\Feature;

use App\Imports\RealVidaPaymentWriter;
use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Commissions\CommissionToDBConverter;
use App\Services\Commissions\ConsultantCommission;
use App\Services\PolicyReactivationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100262 — «Recuperados» counts REAL recoveries only (André 05/10): a policy
 * that was considered cancelled and came back, through the anuladas list sync
 * (rvs:sync-policy-statuses --complete) or the manual route. Each writes ONE
 * 'reactivated' row dated by the business date; registration time is
 * created_at. The import's self-heal of a FALSE cancellation (annulled receipt
 * reissued for a period that still has a live receipt) writes an 'active' row,
 * which neither the dashboard nor the LF-150 'R' credit reads. Re-runs and
 * re-imports must not flap.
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
        CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);
        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT', 'acronym' => 'VT',
        ]);
        $this->active = PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);
        // Registration (import / sync / click) happens on 4 Oct; the business events are in Jul–Sep.
        $this->travelTo(Carbon::create(2026, 10, 4, 10, 0, 0));
    }

    /** A policy cancelled by a previous import (cycle stamped, 'cancelled' row). */
    private function cancelledPolicy(string $number, string $cancelDate = '2026-07-01'): Policy
    {
        $owner = User::factory()->create(['can_access_insurance' => true]);
        $owner->assignRole('Consultant');
        $policy = Policy::create([
            'number' => $number,
            'start_date' => '2025-01-10',
            'cancel_date' => $cancelDate,
            'cancellation_cycle_year' => 2026,
            'cancellation_cycle_month' => (int) substr($cancelDate, 5, 2),
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->active->id,
            'user_id' => $owner->id,
        ]);
        PolicyStatusHistory::create([
            'policy_id' => $policy->id, 'status' => 'cancelled', 'effective_date' => $cancelDate,
            'notes' => 'RVS import: cancellation',
        ]);

        return $policy;
    }

    /** A receipt row for one month's period ('2026-08' → 1–31 Aug, due on the 5th). */
    private function receipt(Policy $policy, string $month, string $status): array
    {
        $from = Carbon::parse($month . '-01');

        return [
            'policy_id' => $policy->id,
            'receipt_number' => "R-{$policy->id}-{$month}-{$status}",
            'period_from' => $from->toDateString(),
            'period_to' => $from->copy()->endOfMonth()->toDateString(),
            'due_date' => $from->copy()->addDays(4)->toDateString(),
            'payment_status' => $status,
        ] + ($status === 'paid' ? ['payment_date' => $from->toDateString()] : []);
    }

    private function liveReceipt(Policy $policy, string $month): void
    {
        PolicyPayment::create($this->receipt($policy, $month, 'paid'));
    }

    /** Real Vida import of the annulled receipt for $month (the path that stamps cancellations). */
    private function importAnnulled(Policy $policy, string $month): void
    {
        $stats = [];
        (new RealVidaPaymentWriter(10, 2026))->applyPayment(
            $policy->fresh(), $this->receipt($policy, $month, 'cancelled'), true, $stats,
        );
    }

    /** rvs:sync-policy-statuses --complete with a list that no longer has the policy. */
    private function syncListWithout(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lf100262_') . '.txt';
        file_put_contents($path, "Apólices anuladas\n99/999999 OUTRO CLIENTE\n");
        $this->artisan('rvs:sync-policy-statuses', ['file' => $path, '--complete' => true, '--force' => true])
            ->assertExitCode(0);
        @unlink($path);
    }

    private function rows(Policy $policy, string $status)
    {
        return PolicyStatusHistory::where('policy_id', $policy->id)->where('status', $status)->orderBy('id')->get();
    }

    // --- (1) self-heal of a FALSE cancellation: never a recovery -------------

    public function test_self_heal_of_a_false_cancellation_writes_an_active_row_not_a_reactivation(): void
    {
        $policy = $this->cancelledPolicy('07/910001');
        $this->liveReceipt($policy, '2026-07'); // reissued July receipt: the cancellation was false

        $this->importAnnulled($policy, '2026-07');

        $this->assertNull($policy->fresh()->cancel_date);
        $this->assertCount(0, $this->rows($policy, 'reactivated'));
        $active = $this->rows($policy, 'active')->sole();
        $this->assertSame(PolicyStatusHistory::NOTE_FALSE_CANCELLATION_LIFTED, $active->notes);
        $this->assertSame('2026-07-01', $active->effective_date->toDateString());
        // statusAt reads the false cancellation as undone from its own date.
        $this->assertSame('active', PolicyStatusHistory::statusAt($policy, Carbon::create(2026, 7, 15)));
    }

    public function test_reimporting_a_self_healed_policy_writes_nothing_more(): void
    {
        $policy = $this->cancelledPolicy('07/910002');
        $this->liveReceipt($policy, '2026-07');

        foreach (range(1, 3) as $i) {
            $this->importAnnulled($policy, '2026-07');
        }

        $this->assertNull($policy->fresh()->cancel_date);
        $this->assertCount(1, $this->rows($policy, 'cancelled'));
        $this->assertCount(1, $this->rows($policy, 'active'));
        $this->assertCount(0, $this->rows($policy, 'reactivated'));
    }

    /** Review A of #540: annulled Jan, paid Mar, annulled Jul; files re-imported out of order. */
    public function test_an_old_annulled_receipt_does_not_lift_a_later_genuine_cancellation(): void
    {
        $policy = $this->cancelledPolicy('07/910003');
        Policy::whereKey($policy->id)->update(['cancel_date' => null, 'cancellation_cycle_year' => null, 'cancellation_cycle_month' => null]);
        PolicyStatusHistory::where('policy_id', $policy->id)->delete();
        $this->liveReceipt($policy, '2026-03');

        foreach (range(1, 3) as $i) {
            $this->importAnnulled($policy, '2026-07');
            $this->importAnnulled($policy, '2026-01');
        }

        $this->assertSame('2026-07-05', Carbon::parse($policy->fresh()->cancel_date)->toDateString());
        $this->assertCount(1, $this->rows($policy, 'cancelled'));
        $this->assertCount(0, $this->rows($policy, 'active'));
        $this->assertCount(0, $this->rows($policy, 'reactivated'));
    }

    /** Review B of #540, scenario C: a July receipt cannot undo an August cancellation. */
    public function test_a_live_receipt_before_the_cancellation_does_not_lift_it(): void
    {
        $policy = $this->cancelledPolicy('07/910004', '2026-08-05');
        $this->liveReceipt($policy, '2026-07');

        $this->importAnnulled($policy, '2026-07');

        $this->assertSame('2026-08-05', Carbon::parse($policy->fresh()->cancel_date)->toDateString());
        $this->assertCount(0, $this->rows($policy, 'active'));
    }

    // --- (2) REAL recovery: anuladas list sync / manual route ---------------

    public function test_list_sync_recovery_writes_one_reactivated_row_dated_by_the_first_paid_period_after_the_cancel(): void
    {
        $policy = $this->cancelledPolicy('07/910005');
        $this->liveReceipt($policy, '2026-06'); // before the cancellation: proves nothing
        $this->liveReceipt($policy, '2026-10'); // a later period
        $this->liveReceipt($policy, '2026-09'); // first paid period on/after 1 Jul → the return

        $this->syncListWithout();

        $this->assertNull($policy->fresh()->cancel_date);
        $row = $this->rows($policy, 'reactivated')->sole();
        $this->assertSame('2026-09-01', $row->effective_date->toDateString());
        $this->assertSame('2026-10-04', $row->created_at->toDateString());
    }

    public function test_list_sync_recovery_without_a_paid_receipt_is_dated_the_sync_day(): void
    {
        $policy = $this->cancelledPolicy('07/910006');
        PolicyPayment::create($this->receipt($policy, '2026-08', 'overdue')); // lingering, unpaid

        $this->syncListWithout();

        $this->assertSame('2026-10-04', $this->rows($policy, 'reactivated')->sole()->effective_date->toDateString());
    }

    public function test_rerunning_the_sync_and_reimporting_the_old_cancellation_do_not_flap(): void
    {
        $policy = $this->cancelledPolicy('07/910007');
        $this->liveReceipt($policy, '2026-09');

        foreach (range(1, 3) as $i) {
            $this->syncListWithout();
            $this->importAnnulled($policy, '2026-07'); // the July cycle re-imported
        }

        $this->assertNull($policy->fresh()->cancel_date);
        $this->assertCount(1, $this->rows($policy, 'cancelled'));
        $this->assertCount(1, $this->rows($policy, 'reactivated'));
    }

    /**
     * No receipt after the cancel (recovery dated the sync day): re-importing
     * the July annulled receipt finds no live receipt, so only the
     * "reactivated on/after this cancel" guard stops it re-stamping.
     */
    public function test_rerunning_without_any_later_receipt_does_not_flap(): void
    {
        $policy = $this->cancelledPolicy('07/910015');
        $this->liveReceipt($policy, '2026-06');

        foreach (range(1, 3) as $i) {
            $this->syncListWithout();
            $this->importAnnulled($policy, '2026-07');
        }

        $this->assertNull($policy->fresh()->cancel_date);
        $this->assertCount(1, $this->rows($policy, 'cancelled'));
        $this->assertCount(1, $this->rows($policy, 'reactivated'));
    }

    public function test_a_new_cancellation_after_the_recovery_is_still_stamped(): void
    {
        $policy = $this->cancelledPolicy('07/910008');
        $this->liveReceipt($policy, '2026-08');
        $this->syncListWithout(); // back on 1 Aug

        $this->importAnnulled($policy, '2026-10'); // genuinely cancelled again in October

        $this->assertSame('2026-10-05', Carbon::parse($policy->fresh()->cancel_date)->toDateString());
        $this->assertCount(2, $this->rows($policy, 'cancelled'));
    }

    public function test_manual_reactivation_is_dated_the_day_of_the_action(): void
    {
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');
        $policy = $this->cancelledPolicy('07/910009');

        $this->actingAs($ceo)->postJson(route('policy.reactivate', $policy->id))->assertOk();

        $this->assertNull($policy->fresh()->cancel_date);
        $this->assertSame('2026-10-04', $this->rows($policy, 'reactivated')->sole()->effective_date->toDateString());
    }

    // --- (3) dashboard «Recuperados» ----------------------------------------

    public function test_dashboard_recuperados_counts_real_recoveries_in_the_business_month_and_not_self_heals(): void
    {
        $healed = $this->cancelledPolicy('07/910010');
        $this->liveReceipt($healed, '2026-07');
        $this->importAnnulled($healed, '2026-07'); // false cancellation: not a recovery

        $viaSync = $this->cancelledPolicy('07/910011');
        $this->liveReceipt($viaSync, '2026-09');
        $this->syncListWithout(); // registered 4 Oct, back on 1 Sep

        $viaService = $this->cancelledPolicy('07/910012');
        app(PolicyReactivationService::class)->reactivate($viaService, null, 'teste', Carbon::create(2026, 8, 20));

        $ceo = User::factory()->create(['can_access_insurance' => true]);
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)->get(route('dashboard.analyse'))->assertInertia(fn (Assert $page) => $page
            ->where('resultados.dash.recuperados', [0, 0, 0, 0, 0, 0, 0, 1, 1, 0, 0, 0])
        );
    }

    // --- (4) LF-150 'R' credit ----------------------------------------------

    private function seedJulyClawback(Policy $policy, float $amount): void
    {
        $this->seedClawback($policy, 7, $amount, '2026-07-01');
    }

    /** A prior-month 'C' row, as the converter writes it (cancel_date = the policy's at generation). */
    private function seedClawback(Policy $policy, int $month, float $amount, ?string $cancelDate): void
    {
        $commission = Commission::create([
            'month' => $month, 'year' => 2026, 'user_id' => $policy->user_id,
            'commission_status_id' => CommissionStatus::where('slug', 'pending-receipt')->value('id'),
            'gross_commission' => -$amount, 'net_amount' => -$amount, 'commission_refund_total' => $amount,
        ]);
        CommissionPolicy::create([
            'commission_id' => $commission->id, 'status' => 'C', 'type' => 'P',
            'policy_number' => $policy->number, 'start_date' => $policy->start_date, 'cancel_date' => $cancelDate,
            'nif' => $policy->taxpayer_number, 'insurance_type' => 'VT', 'payment_splitting' => 'Anual',
            'total_api' => 100, 'total_commission' => $amount, 'charged_base_ammount' => 0, 'base_api' => 100,
            'base_rate' => 0, 'base_commission' => 0, 'charged_complementary_ammount' => 0, 'complementary_api' => 0,
            'complementary_rate' => 0, 'complementary_commission' => 0, 'months_paid' => 0, 'user_id' => $policy->user_id,
        ]);
    }

    private function octoberReversal(Policy $policy): ?CommissionPolicy
    {
        $user = User::find($policy->user_id);
        CommissionToDBConverter::saveToDatabase((new ConsultantCommission($user, 10, 2026))->calculate(), $user->id);
        $october = Commission::where('user_id', $user->id)->where('month', 10)->where('year', 2026)->first();

        return $october
            ? CommissionPolicy::where('commission_id', $october->id)->where('status', 'R')->where('policy_number', $policy->number)->first()
            : null;
    }

    public function test_a_self_healed_policy_gets_no_reversal_credit(): void
    {
        $policy = $this->cancelledPolicy('07/910013');
        $this->seedJulyClawback($policy, 100.00);
        $this->liveReceipt($policy, '2026-07');
        $this->importAnnulled($policy, '2026-07');
        $this->assertNull($policy->fresh()->cancel_date, 'precondition: the false cancellation was lifted');

        $this->assertNull($this->octoberReversal($policy), "A self-heal is not a recovery: no 'R' credit.");
    }

    public function test_a_real_recovery_gets_the_reversal_credit(): void
    {
        $policy = $this->cancelledPolicy('07/910014');
        $this->seedJulyClawback($policy, 100.00);
        $this->liveReceipt($policy, '2026-09');
        $this->syncListWithout();

        $reversal = $this->octoberReversal($policy);
        $this->assertNotNull($reversal, "A real recovery after a 'C' must get its 'R' credit.");
        $this->assertEqualsWithDelta(100.00, (float) $reversal->total_commission, 0.001);
    }

    /**
     * Review C of #540 (MED): really recovered in April, then a FALSE July
     * cancellation (July clawback C=100) lifted by the import. The older
     * 'reactivated' row must not turn the self-heal into an 'R' credit.
     */
    public function test_a_self_heal_after_an_older_real_recovery_gets_no_reversal_credit(): void
    {
        $policy = $this->cancelledPolicy('07/910016', '2026-03-05');
        $this->liveReceipt($policy, '2026-04');
        $this->syncListWithout(); // real recovery, back on 1 Apr
        $this->importAnnulled($policy, '2026-07'); // stamped cancelled 5 Jul
        $this->seedClawback($policy, 7, 100.00, '2026-07-05');
        $this->liveReceipt($policy, '2026-07');
        $this->importAnnulled($policy, '2026-07'); // July is paid: the cancellation was false

        $this->assertSame('2026-04-01', $this->rows($policy, 'reactivated')->sole()->effective_date->toDateString());
        $this->assertSame('2026-07-05', $this->rows($policy, 'active')->sole()->effective_date->toDateString());
        $this->assertNull($this->octoberReversal($policy), "A self-heal is not a recovery, whatever came before: no 'R'.");
    }

    /** Review D of #540, policy F: recovered in July, falsely cancelled in August and repaired. */
    public function test_a_false_cancellation_after_a_recovery_credits_nothing_more(): void
    {
        $policy = $this->cancelledPolicy('07/910017', '2026-06-05');
        $this->seedClawback($policy, 6, 100.00, '2026-06-05');
        $this->liveReceipt($policy, '2026-07');
        $this->syncListWithout(); // back on 1 Jul
        $this->assertEqualsWithDelta(100.00, (float) $this->reversalIn($policy, 7)?->total_commission, 0.001, 'the real recovery is credited once');

        $this->importAnnulled($policy, '2026-08');
        $this->seedClawback($policy, 8, 100.00, '2026-08-05');
        $this->liveReceipt($policy, '2026-08');
        $this->importAnnulled($policy, '2026-08'); // false: August is paid

        $this->assertNull($this->octoberReversal($policy), 'The false August clawback is not credited back.');
    }

    /**
     * The 'R' credits only the C's of the cycle the latest reactivation closes:
     * a C clawed for an earlier FALSE cancellation (lifted, 'active') is not owed.
     */
    public function test_the_reversal_credits_only_the_cycle_the_latest_reactivation_closes(): void
    {
        $policy = $this->cancelledPolicy('07/910018', '2026-02-05');
        $this->seedClawback($policy, 2, 50.00, '2026-02-05');
        $this->liveReceipt($policy, '2026-02');
        $this->importAnnulled($policy, '2026-02'); // false February cancellation lifted
        $this->importAnnulled($policy, '2026-07'); // genuinely cancelled 5 Jul
        $this->seedClawback($policy, 7, 100.00, '2026-07-05');
        $this->liveReceipt($policy, '2026-09');
        $this->syncListWithout(); // back on 1 Sep

        $this->assertCount(1, $this->rows($policy, 'active'));
        $reversal = $this->octoberReversal($policy);
        $this->assertNotNull($reversal);
        $this->assertEqualsWithDelta(100.00, (float) $reversal->total_commission, 0.001);
    }

    /**
     * A false cancellation in the SAME month as the recovery's business date
     * (back on 1 Jul, falsely cancelled 20 Jul) sits after the recovery. A C
     * with no cancel_date clawed in the July run is dated by its commission
     * month (1 Jul): inside the recovery month, outside the [cancelled, active]
     * window of 20 Jul; only "latest row is 'active'" then refuses the 'R'.
     *
     * @dataProvider falseClawbackCancelDates
     */
    public function test_a_self_heal_in_the_recovery_month_gets_no_reversal_credit(?string $falseCancelDate, int $clawbackMonth): void
    {
        $policy = $this->cancelledPolicy('07/910025', '2026-06-05');
        $this->seedClawback($policy, 6, 100.00, '2026-06-05');
        $policy->update(['cancel_date' => null, 'cancellation_cycle_year' => null, 'cancellation_cycle_month' => null]);
        PolicyStatusHistory::create(['policy_id' => $policy->id, 'status' => 'reactivated', 'effective_date' => '2026-07-01']);
        $this->assertEqualsWithDelta(100.00, (float) $this->reversalIn($policy, 7)?->total_commission, 0.001);

        PolicyStatusHistory::create(['policy_id' => $policy->id, 'status' => 'cancelled', 'effective_date' => '2026-07-20']);
        PolicyStatusHistory::create(['policy_id' => $policy->id, 'status' => 'active', 'effective_date' => '2026-07-20',
            'notes' => PolicyStatusHistory::NOTE_FALSE_CANCELLATION_LIFTED]);
        $this->seedClawback($policy, $clawbackMonth, 100.00, $falseCancelDate);

        $this->assertNull($this->octoberReversal($policy));
    }

    /**
     * Review E of #540 (MED-1): two REAL cycles. Cancelled 10 May (C 100),
     * back 1 Jun, cancelled 10 Jul (C 80), back 1 Aug. Whether or not a run
     * fell inside the short June window to emit the first R, the consultant
     * ends at zero: R 100 in June + R 80 in August, or R 180 in August.
     *
     * @dataProvider firstReversalEmitted
     */
    public function test_two_real_cycles_are_credited_in_full_even_when_the_first_r_was_never_emitted(bool $juneRun): void
    {
        $policy = $this->cancelledPolicy('07/910027', '2026-05-10');
        $this->seedClawback($policy, 5, 100.00, '2026-05-10');
        $this->backOn($policy, '2026-06-01');
        if ($juneRun) {
            $this->assertEqualsWithDelta(100.00, (float) $this->reversalIn($policy, 6)?->total_commission, 0.001);
        }

        $this->cancelOn($policy, '2026-07-10');
        $this->seedClawback($policy, 7, 80.00, '2026-07-10');
        $this->backOn($policy, '2026-08-01');

        $this->assertEqualsWithDelta($juneRun ? 80.00 : 180.00, (float) $this->reversalIn($policy, 8)?->total_commission, 0.001);
    }

    public static function firstReversalEmitted(): array
    {
        return ['June run emitted R 100' => [true], 'no run while active' => [false]];
    }

    /**
     * Only a FALSE cancellation's C is left out: real cycle (R never emitted),
     * then a false July cancellation (C 80, lifted), then a real August one
     * (C 70), back 1 Sep → 100 + 70.
     */
    public function test_only_the_false_cancellation_clawback_is_left_out_of_the_reversal(): void
    {
        $policy = $this->cancelledPolicy('07/910028', '2026-05-10');
        $this->seedClawback($policy, 5, 100.00, '2026-05-10');
        $this->backOn($policy, '2026-06-01');

        PolicyStatusHistory::create(['policy_id' => $policy->id, 'status' => 'cancelled', 'effective_date' => '2026-07-05']);
        PolicyStatusHistory::create(['policy_id' => $policy->id, 'status' => 'active', 'effective_date' => '2026-07-05',
            'notes' => PolicyStatusHistory::NOTE_FALSE_CANCELLATION_LIFTED]);
        $this->seedClawback($policy, 7, 80.00, '2026-07-05');

        $this->cancelOn($policy, '2026-08-10');
        $this->seedClawback($policy, 8, 70.00, '2026-08-10');
        $this->backOn($policy, '2026-09-01');

        $this->assertEqualsWithDelta(170.00, (float) $this->octoberReversal($policy)?->total_commission, 0.001);
    }

    private function backOn(Policy $policy, string $date): void
    {
        $policy->update(['cancel_date' => null, 'cancellation_cycle_year' => null, 'cancellation_cycle_month' => null]);
        PolicyStatusHistory::create(['policy_id' => $policy->id, 'status' => 'reactivated', 'effective_date' => $date]);
    }

    private function cancelOn(Policy $policy, string $date): void
    {
        $policy->update(['cancel_date' => $date, 'cancellation_cycle_year' => 2026, 'cancellation_cycle_month' => (int) substr($date, 5, 2)]);
        PolicyStatusHistory::create(['policy_id' => $policy->id, 'status' => 'cancelled', 'effective_date' => $date]);
    }

    public static function falseClawbackCancelDates(): array
    {
        return ['August C dated 20 Jul' => ['2026-07-20', 8], 'July C without cancel_date' => [null, 7]];
    }

    private function reversalIn(Policy $policy, int $month): ?CommissionPolicy
    {
        $user = User::find($policy->user_id);
        CommissionToDBConverter::saveToDatabase((new ConsultantCommission($user, $month, 2026))->calculate(), $user->id);
        $commission = Commission::where('user_id', $user->id)->where('month', $month)->where('year', 2026)->first();

        return $commission
            ? CommissionPolicy::where('commission_id', $commission->id)->where('status', 'R')->where('policy_number', $policy->number)->first()
            : null;
    }

    // --- (5) rule A2: self-heal only when the cancellation's own month is live

    /**
     * Cancelled 5 Jun, nothing live in Jun/Jul, an Aug receipt annulled and
     * reissued live: the policy left and came back. The import does not lift
     * it; the anuladas list sync records the recovery. Same outcome whichever
     * job runs first.
     *
     * @dataProvider jobOrders
     */
    public function test_a_live_receipt_only_for_a_later_month_is_a_recovery_in_either_job_order(bool $importFirst): void
    {
        $policy = $this->cancelledPolicy('07/910019', '2026-06-05');
        $this->seedClawback($policy, 6, 100.00, '2026-06-05');
        $this->liveReceipt($policy, '2026-08');

        if ($importFirst) {
            $this->importAnnulled($policy, '2026-08');
            $this->assertSame('2026-06-05', Carbon::parse($policy->fresh()->cancel_date)->toDateString(), 'the import leaves it cancelled');
            $this->assertSame('cancelled', PolicyStatusHistory::statusAt($policy, Carbon::create(2026, 7, 15)));
            $this->syncListWithout();
        } else {
            $this->syncListWithout();
            $this->importAnnulled($policy, '2026-08');
        }

        $this->assertNull($policy->fresh()->cancel_date);
        $this->assertCount(1, $this->rows($policy, 'cancelled'));
        $this->assertCount(0, $this->rows($policy, 'active'));
        $this->assertSame('2026-08-01', $this->rows($policy, 'reactivated')->sole()->effective_date->toDateString());
        $this->assertEqualsWithDelta(100.00, (float) $this->octoberReversal($policy)?->total_commission, 0.001);
    }

    public static function jobOrders(): array
    {
        return ['import first' => [true], 'sync first' => [false]];
    }

    /** A2 reads coverage, not the period start: a quarterly receipt (Jun–Aug) covers a July cancellation. */
    public function test_a_live_receipt_whose_period_covers_the_cancellation_month_lifts_it(): void
    {
        $policy = $this->cancelledPolicy('07/910020', '2026-07-05');
        PolicyPayment::create([
            'policy_id' => $policy->id, 'receipt_number' => 'R-Q-0608', 'period_from' => '2026-06-01',
            'period_to' => '2026-08-31', 'due_date' => '2026-06-05', 'payment_status' => 'paid', 'payment_date' => '2026-06-01',
        ]);

        $stats = [];
        (new RealVidaPaymentWriter(10, 2026))->applyPayment($policy->fresh(), [
            'policy_id' => $policy->id, 'receipt_number' => 'R-Q-0608-A', 'period_from' => '2026-06-01',
            'period_to' => '2026-08-31', 'due_date' => '2026-07-05', 'payment_status' => 'cancelled',
        ], true, $stats);

        $this->assertNull($policy->fresh()->cancel_date);
        $this->assertCount(1, $this->rows($policy, 'active'));
    }

    // --- (6) business date of a list-sync recovery --------------------------

    /** Cancelled 5 Jul, the July receipt paid on 20 Jul: back that month, dated the cancel day (never before it). */
    public function test_a_receipt_for_the_cancellation_month_paid_after_it_dates_the_return_on_the_cancel_day(): void
    {
        $policy = $this->cancelledPolicy('07/910021', '2026-07-05');
        PolicyPayment::create(['payment_date' => '2026-07-20'] + $this->receipt($policy, '2026-07', 'paid'));
        $this->liveReceipt($policy, '2026-08');

        $this->syncListWithout();

        $this->assertSame('2026-07-05', $this->rows($policy, 'reactivated')->sole()->effective_date->toDateString());
        $this->assertSame('active', PolicyStatusHistory::statusAt($policy, Carbon::create(2026, 7, 15)));
    }

    /**
     * Review E of #540 (MED-2, E8): list cancellation on 10 Jun while the June
     * receipt was ALREADY paid; back in September. The return is the September
     * receipt, never 1 Jun (before its own cancellation).
     */
    public function test_a_receipt_paid_before_the_cancellation_does_not_date_the_return(): void
    {
        $policy = $this->cancelledPolicy('07/910026', '2026-06-10');
        $this->liveReceipt($policy, '2026-06'); // paid 1 Jun, before the cancellation
        $this->liveReceipt($policy, '2026-09');

        $this->syncListWithout();

        $this->assertSame('2026-09-01', $this->rows($policy, 'reactivated')->sole()->effective_date->toDateString());
        $this->assertSame('cancelled', PolicyStatusHistory::statusAt($policy, Carbon::create(2026, 7, 15)));
        $this->assertSame('active', PolicyStatusHistory::statusAt($policy, Carbon::create(2026, 9, 15)));
        $this->assertCount(4, PolicyStatusHistory::getMissedWalletMonths($policy, Carbon::create(2026, 10, 31)), 'Jun, Jul, Aug, Sep');
    }

    /** A future period paid in advance does not postpone a return already observed on the sync day. */
    public function test_the_return_is_never_dated_after_the_sync_day(): void
    {
        $policy = $this->cancelledPolicy('07/910022');
        $this->liveReceipt($policy, '2026-11');

        $this->syncListWithout(); // 4 Oct

        $this->assertSame('2026-10-04', $this->rows($policy, 'reactivated')->sole()->effective_date->toDateString());
    }

    /**
     * A cancellation dated AFTER the sync day (effective at month end) that
     * leaves the list: the return is floored at the cancellation, so the
     * timeline never reads it as cancelled from then on.
     */
    public function test_a_future_dated_cancellation_lifted_by_the_list_never_reads_as_cancelled(): void
    {
        $policy = $this->cancelledPolicy('07/910029', '2026-10-20');

        $this->syncListWithout(); // 4 Oct

        $this->assertSame('2026-10-20', $this->rows($policy, 'reactivated')->sole()->effective_date->toDateString());
        $this->assertSame('active', PolicyStatusHistory::statusAt($policy, Carbon::create(2026, 11, 15)));
    }

    // --- (7) wallet catch-up ------------------------------------------------

    /** A lifted false cancellation opens no missed-renewal window, even when a reactivation follows it. */
    public function test_a_lifted_false_cancellation_opens_no_missed_wallet_months(): void
    {
        $healed = $this->cancelledPolicy('07/910023');
        PolicyStatusHistory::create(['policy_id' => $healed->id, 'status' => 'active', 'effective_date' => '2026-07-01']);
        PolicyStatusHistory::create(['policy_id' => $healed->id, 'status' => 'reactivated', 'effective_date' => '2026-09-01']);

        $real = $this->cancelledPolicy('07/910024');
        PolicyStatusHistory::create(['policy_id' => $real->id, 'status' => 'reactivated', 'effective_date' => '2026-09-01']);

        $target = Carbon::create(2026, 10, 31);
        $this->assertSame([], PolicyStatusHistory::getMissedWalletMonths($healed, $target));
        $this->assertCount(3, PolicyStatusHistory::getMissedWalletMonths($real, $target), 'control: a real Jul→Sep gap misses Jul, Aug, Sep');
    }
}
