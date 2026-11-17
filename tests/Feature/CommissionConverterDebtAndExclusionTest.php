<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Services\Commissions\CommissionSummary;
use App\Services\Commissions\CommissionToDBConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100846 — the money audit (t43, 15/11) found four converter/summary rules
 * no test pinned: mutants removing them left the 37 money test files green.
 *  - D1 the cancellation-debt deduction never takes more than the month's net
 *  - D4 a payout-off month («recebe comissões» desligado) stays at net 0 even
 *       after a DF exclusion recomputes the net
 *  - D5 an excluded reversal ('R') row comes out of the gross
 *  - S1 dropping refunds of unpaid lines also lowers that type's refund
 * Summaries are built by hand, as in CommissionReproducibilityTest.
 */
class CommissionConverterDebtAndExclusionTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private Policy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('TeamDirector', 'web');
        BaseCommissionCalculator::forgetReceiptCoverage();
        CommissionStatus::forceCreate(['slug' => 'pending-receipt', 'name' => 'Pendente']);

        $this->agent = User::factory()->create();
        $this->agent->assignRole('TeamDirector');
        $sector = BusinessSector::create(['name' => 'Seguros', 'slug' => 'seguros']);
        $type = InsuranceType::forceCreate(['business_sector_id' => $sector->id, 'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VH']);
        $this->policy = Policy::create([
            'number' => '07/846001', 'start_date' => '2025-06-01', 'base_api' => 100, 'complementary_api' => 0,
            'taxpayer_number' => '123456789', 'insurance_type_id' => $type->id,
            'policy_status_id' => PolicyStatus::forceCreate(['name' => 'Ativa'])->id, 'user_id' => $this->agent->id,
        ]);
    }

    private function commission(): Commission
    {
        return Commission::where('user_id', $this->agent->id)->where('month', 3)->where('year', 2026)->firstOrFail();
    }

    private function excludeRow(string $status): void
    {
        CommissionPolicy::where('commission_id', $this->commission()->id)->where('status', $status)->firstOrFail()
            ->update(['excluded_at' => now(), 'excluded_by' => $this->agent->id, 'exclusion_reason' => 'teste']);
    }

    public function test_a_debt_larger_than_the_net_takes_only_the_net_and_keeps_the_rest_owed(): void
    {
        CancellationDebtBalance::create(['user_id' => $this->agent->id, 'entry_type' => 'imported',
            'amount' => 500.0, 'balance_after' => 500.0, 'description' => 'Dívida histórica']);
        $s = new CommissionSummary(3, 2026);
        $s->total_api = 1000;
        $s->gross_commission = 120.00;
        $s->net_amount = 120.00;
        $s->getPersonal()->addActivePolicy(['policy' => $this->policy, 'total_api' => 100, 'total_commission' => 120.00]);

        CommissionToDBConverter::saveToDatabase($s, $this->agent->id);

        $c = $this->commission();
        $this->assertEqualsWithDelta(120.00, (float) $c->cancellation_debt_deducted, 0.001, 'the whole net, not the whole debt');
        $this->assertEqualsWithDelta(0.00, (float) $c->net_amount, 0.001, 'never negative');
        $last = CancellationDebtBalance::where('user_id', $this->agent->id)->orderByDesc('id')->first();
        $this->assertSame('commission_deduction', $last->entry_type);
        $this->assertEqualsWithDelta(380.00, (float) $last->balance_after, 0.001, 'the rest is still owed');
    }

    public function test_a_payout_off_month_stays_at_zero_after_an_exclusion_recomputes_the_net(): void
    {
        $fresh = function (): CommissionSummary {
            $s = new CommissionSummary(3, 2026);
            $s->payout_off = true;
            $s->total_api = 1000;
            $s->gross_commission = 350.00;
            $s->commission_refund_total = 50.00;
            $s->net_amount = 0.0;
            $s->getTeam()->addCancelledPolicy(['policy' => $this->policy, 'total_api' => 100, 'total_commission' => 50.00, 'months_paid' => 6]);

            return $s;
        };
        CommissionToDBConverter::saveToDatabase($fresh(), $this->agent->id);
        $this->assertEqualsWithDelta(50.00, (float) $this->commission()->cancellation_debt_created, 0.001, 'live control: the refund is owed before the exclusion');
        $this->excludeRow('C');

        CommissionToDBConverter::saveToDatabase($fresh(), $this->agent->id);

        $c = $this->commission();
        $this->assertEqualsWithDelta(400.00, (float) $c->gross_commission, 0.001, 'live control: the exclusion did recompute the gross');
        $this->assertEqualsWithDelta(0.00, (float) $c->net_amount, 0.001, 'nothing to pay in a payout-off month');
        $this->assertEqualsWithDelta(0.00, (float) $c->retention_fund, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $c->cancellation_debt_deducted, 0.001);
        // Debt = the refunds that remain, without the one the DF excluded (CommissionToDBConverter, LF-1393).
        $this->assertEqualsWithDelta(0.00, (float) $c->cancellation_debt_created, 0.001);
    }

    public function test_an_excluded_reversal_comes_out_of_the_gross(): void
    {
        $fresh = function (): CommissionSummary {
            $s = new CommissionSummary(3, 2026);
            $s->total_api = 1000;
            $s->gross_commission = 400.00;
            $s->net_amount = 400.00;
            $s->getPersonal()->addReversalPolicy(['policy' => $this->policy, 'total_api' => 100, 'total_commission' => 30.00, 'months_paid' => 6]);

            return $s;
        };
        CommissionToDBConverter::saveToDatabase($fresh(), $this->agent->id);
        $this->assertEqualsWithDelta(400.00, (float) $this->commission()->gross_commission, 0.001);
        $this->excludeRow('R');

        CommissionToDBConverter::saveToDatabase($fresh(), $this->agent->id);

        $this->assertEqualsWithDelta(370.00, (float) $this->commission()->gross_commission, 0.001, 'the €30 reversal is no longer credited');
    }

    public function test_dropping_refunds_lowers_that_types_refund_too(): void
    {
        $s = new CommissionSummary(3, 2026);
        $team = $s->getTeam();
        $team->commission_refund = 80.00;
        $team->addCancelledPolicy(['policy' => $this->policy, 'total_commission' => 50.00]);
        $team->addCancelledPolicy(['policy' => $this->policy, 'total_commission' => 30.00]);

        $removed = $team->dropCancelledPolicies(fn ($line) => $line['total_commission'] === 50.00);

        $this->assertSame(50.0, $removed);
        $this->assertSame(1, $team->nrCancelledPolicies());
        $this->assertSame(30.0, $team->commission_refund, 'the stored per-type refund (breakdown/PDF) follows the total');
    }
}
