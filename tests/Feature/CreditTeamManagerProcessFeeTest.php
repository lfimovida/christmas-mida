<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\CommissionSetting;
use App\Models\Funding;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Commissions\CreditTeamManagerCommission;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * LF-100903 (audit round 4, commission inputs): the Gestora de Crédito's
 * per-process fee (LF-148) = her rate × the deed amount of every credit
 * process ASSIGNED to her that hits the commission month. Mutants G1-G3
 * survived every test: the calculator had none.
 */
class CreditTeamManagerProcessFeeTest extends TestCase
{
    use RefreshDatabase;

    private ProposalStatus $deeded;

    protected function setUp(): void
    {
        parent::setUp();
        // Rates are dated from when they are set: a fixed day inside the month computed.
        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->deeded = ProposalStatus::where('slug', 'funding-deeded')->first()
            ?? tap((new ProposalStatus)->forceFill(['slug' => 'funding-deeded', 'name' => 'Escriturado', 'business_sector_id' => 2]))->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function gc(): User
    {
        $u = User::factory()->create();
        $u->assignRole('CreditTeamManager');

        return $u->fresh();
    }

    private function deed(?User $gc, float $amount, int $month = 11, int $year = 2026): Funding
    {
        static $n = 0;
        $proposal = new Proposal;
        $proposal->forceFill(['business_sector_id' => 2, 'proposal_status_id' => $this->deeded->id, 'stage' => 'Escriturado', 'credit_manager_id' => $gc?->id])->save();

        return Funding::create([
            'number' => 'LFS.11.'.str_pad((string) ++$n, 3, '0', STR_PAD_LEFT), 'deed_date' => "{$year}-{$month}-10",
            'deed_amount' => $amount, 'proposal_id' => $proposal->id, 'commission_month' => $month, 'commission_year' => $year,
        ]);
    }

    private function feeFor(User $gc)
    {
        return (new CreditTeamManagerCommission($gc, 11, 2026))->calculate();
    }

    /** G2: only processes assigned to HER pay her, never another GC's. */
    public function test_only_her_assigned_processes_pay_the_fee(): void
    {
        $her = $this->gc();
        $other = $this->gc();
        $this->deed($her, 200000);
        $this->deed($other, 300000);
        $this->deed(null, 100000);

        $s = $this->feeFor($her);
        $this->assertSame(200000.0, (float) $s->total_api);
        $this->assertSame(500.0, (float) $s->gross_commission); // 0.25 % default
        $this->assertCount(1, $s->getTeamOverride()->getMembers());
    }

    /** G3: her own exception rate wins over the role-wide one. */
    public function test_her_exception_rate_is_used(): void
    {
        $her = $this->gc();
        $other = $this->gc();
        CommissionSetting::setCreditGcProcessFeeException($her, '0.004', $her->id, 'teste');
        $this->deed($her, 100000);
        $this->deed($other, 100000);

        $this->assertSame(400.0, (float) $this->feeFor($her)->gross_commission);
        $this->assertSame(250.0, (float) $this->feeFor($other)->gross_commission, 'no exception: the role rate');
    }

    /** G1: a process with no deed amount is not a receipt line. */
    public function test_a_zero_deed_amount_is_no_receipt_line(): void
    {
        $her = $this->gc();
        $this->deed($her, 0);
        $this->deed($her, 120000);

        $s = $this->feeFor($her);
        $this->assertSame(300.0, (float) $s->gross_commission);
        $this->assertCount(1, $s->getTeamOverride()->getMembers());
    }
}
