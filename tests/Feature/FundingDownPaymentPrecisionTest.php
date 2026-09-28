<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * "Valor de Entrada" above one million.
 *
 * funding_proposals.down_payment was left at decimal(10,4) when the other
 * monetary columns were widened to decimal(15,2), so anything over 999.999,9999
 * passed the emission validator (which already allowed twelve digits) and then
 * died on INSERT with SQLSTATE[22003]. A CreditTeamManager hit it on 2026-08-25
 * with an entry of 2.134.567 € — the value used throughout this test.
 */
class FundingDownPaymentPrecisionTest extends TestCase
{
    use RefreshDatabase;

    /** The client's value, comfortably past the old decimal(10,4) ceiling. */
    private const LARGE_DOWN_PAYMENT = 2134567.00;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeProposal(User $creator): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'Em Análise',
            'priority'           => 'media',
        ]);
    }

    private function makeFundingProposal(Proposal $proposal): FundingProposal
    {
        return FundingProposal::create([
            'proposal_id'                  => $proposal->id,
            'requested_capital'            => 1234567.00,
            'financing_type'               => 'Financiamento a 100%',
            'down_payment'                 => 1000.00,
            'loan_capital'                 => 0,
            'acquisition_value'            => 3000000.00,
            'acquisition_value_submitted'  => 3000000.00,
        ]);
    }

    /**
     * The column itself — the actual defect. Before the widening this write
     * threw SQLSTATE[22003] and rolled the whole emission back.
     */
    public function test_the_column_stores_a_down_payment_above_one_million(): void
    {
        $proposal = $this->makeProposal($this->makeUser('Consultant'));

        $funding = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 1234567.00,
            'financing_type'    => 'Financiamento a 100%',
            'down_payment'      => self::LARGE_DOWN_PAYMENT,
            'loan_capital'      => 0,
        ]);

        $this->assertEqualsWithDelta(
            self::LARGE_DOWN_PAYMENT,
            (float) $funding->fresh()->down_payment,
            0.001,
            'down_payment must survive the round-trip unrounded'
        );
    }

    /**
     * down_payment must match the columns it is compared against; a narrower one
     * is what let the validator and the schema disagree in the first place.
     */
    public function test_down_payment_has_the_same_precision_as_the_other_monetary_columns(): void
    {
        $types = [];
        foreach (DB::select('SHOW COLUMNS FROM funding_proposals') as $column) {
            $types[$column->Field] = strtolower($column->Type);
        }

        $this->assertSame($types['requested_capital'], $types['down_payment']);
        $this->assertSame($types['acquisition_value'], $types['down_payment']);
        $this->assertSame($types['loan_capital'], $types['down_payment']);
    }

    /**
     * The GC's edit screen. Its ceiling used to be 999.999,99 — aligned with the
     * old column, but out of step with the emission form the same value came in
     * through.
     */
    public function test_the_gc_can_save_a_down_payment_above_one_million(): void
    {
        $creditManager = $this->makeUser('CreditManager');
        $proposal = $this->makeProposal($this->makeUser('Consultant'));
        $funding = $this->makeFundingProposal($proposal);

        $response = $this->actingAs($creditManager)->patch(
            route('process.update-funding-details', ['id' => $proposal->id]),
            [
                'financing_type' => 'Financiamento a 100%',
                'down_payment'   => self::LARGE_DOWN_PAYMENT,
                'loan_capital'   => 500000.00,
                'notes'          => null,
            ]
        );

        $response->assertSessionHasNoErrors();

        $this->assertEqualsWithDelta(
            self::LARGE_DOWN_PAYMENT,
            (float) $funding->fresh()->down_payment,
            0.001
        );
    }

    /**
     * Past the new ceiling it must still be a validation error the user can read
     * — never a driver exception surfacing as a 500.
     */
    public function test_a_down_payment_past_the_ceiling_is_a_validation_error(): void
    {
        $creditManager = $this->makeUser('CreditManager');
        $proposal = $this->makeProposal($this->makeUser('Consultant'));
        $funding = $this->makeFundingProposal($proposal);

        $response = $this->actingAs($creditManager)->patch(
            route('process.update-funding-details', ['id' => $proposal->id]),
            [
                'financing_type' => 'Financiamento a 100%',
                'down_payment'   => 1000000000000.00, // one over the 15,2 ceiling
                'notes'          => null,
            ]
        );

        $response->assertSessionHasErrors('down_payment');

        $this->assertEqualsWithDelta(1000.00, (float) $funding->fresh()->down_payment, 0.001);
    }
}
