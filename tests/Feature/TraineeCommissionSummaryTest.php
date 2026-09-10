<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A Trainee is permanently in mock mode (MockModeService::isMockModeEnabled()
 * is just hasRole('Trainee')), while the mock branch of getCommissionSummary()
 * only answers ids shaped like mock_commission_*. Any other id used to reach
 * the mock-mode fail-safe, which throws a bare \Exception — so opening the
 * "Recibo" modal answered a 500 instead of an error message.
 */
class TraineeCommissionSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Trainee', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function pendingReceiptStatus(): CommissionStatus
    {
        $status = CommissionStatus::where('slug', 'pending-receipt')->first();

        if (!$status) {
            $status = new CommissionStatus();
            $status->name = 'Pendente de Recibo';
            $status->slug = 'pending-receipt';
            $status->save();
        }

        return $status;
    }

    private function commissionFor(User $user, int $year, int $month): Commission
    {
        return Commission::create([
            'user_id' => $user->id,
            'year' => $year,
            'month' => $month,
            'commission_status_id' => $this->pendingReceiptStatus()->id,
            'total_api' => 15000,
            'gross_commission' => 1200,
            'retention_fund' => 120,
            'net_amount' => 1080,
        ]);
    }

    public function test_trainee_opening_a_real_commission_gets_a_clean_error_not_a_500(): void
    {
        $trainee = User::factory()->create();
        $trainee->assignRole('Trainee');

        $commission = $this->commissionFor($trainee, 2026, 3);
        GeneralSetting::publishCommissionMonth(2026, 3);

        $response = $this->actingAs($trainee)
            ->getJson('/web-api/commission-summary/' . $commission->id);

        $response->assertStatus(404);
        $response->assertJson(['success' => false]);
        $this->assertNotEmpty($response->json('error'));
    }

    public function test_trainee_still_gets_the_mock_summary_for_a_mock_id(): void
    {
        $trainee = User::factory()->create();
        $trainee->assignRole('Trainee');

        $response = $this->actingAs($trainee)
            ->getJson('/web-api/commission-summary/mock_commission_2026_3');

        $response->assertOk();
        $response->assertJson([
            'is_mock' => true,
            'month' => 3,
            'year' => 2026,
        ]);
    }

    public function test_consultant_still_gets_their_own_commission_summary(): void
    {
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $commission = $this->commissionFor($consultant, 2026, 3);
        GeneralSetting::publishCommissionMonth(2026, 3);

        $response = $this->actingAs($consultant)
            ->getJson('/web-api/commission-summary/' . $commission->id);

        $response->assertOk();
        $response->assertJson([
            'id' => $commission->id,
            'month' => 3,
            'year' => 2026,
        ]);
    }
}
