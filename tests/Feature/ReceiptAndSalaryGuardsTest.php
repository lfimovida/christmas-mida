<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Support\PayFlags;
use Database\Seeders\CommissionStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LF-100847 — guards the money audit (t43, 15/11) found unpinned:
 *  - CR1 a team director passes canAccessCommission for a member's commission
 *        (they may VIEW it), so only the «own commissions, or DF/CEO» check
 *        stops them uploading the member's receipt, which moves the commission
 *        to «Pendente de Pagamento». Removing that check left every test green.
 *  - SP4 a second salary payment for the same person and month is refused with
 *        a clear message (the unique index would stop the row anyway, as a 500).
 */
class ReceiptAndSalaryGuardsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 11, 15, 10));
        $this->seed(RolesSeeder::class);
        $this->seed(CommissionStatusSeeder::class);
        Storage::fake('private');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create(['supervisor_id' => $supervisor?->id, 'email_verified_at' => now()]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function upload(User $actor, Commission $commission)
    {
        return $this->actingAs($actor)->post("/api/commissions/{$commission->id}/receipt", [
            'file' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf'),
        ]);
    }

    public function test_a_team_director_can_see_but_not_upload_a_members_receipt(): void
    {
        $director = $this->person('TeamDirector');
        $member = $this->person('Consultant', $director);
        $commission = Commission::create([
            'user_id' => $member->id, 'year' => 2026, 'month' => 10, 'total_api' => 1000,
            'commission_status_id' => CommissionStatus::where('slug', 'pending-receipt')->value('id'),
            'gross_commission' => 321.87, 'retention_fund' => 0, 'net_amount' => 321.87,
        ]);

        $this->upload($director, $commission)->assertForbidden();
        $this->assertNull($commission->fresh()->receipt, 'no receipt attached');
        $this->assertSame('pending-receipt', $commission->fresh()->commissionStatus->slug, 'status unchanged');

        // Live control: the owner can, and that is what moves the status.
        $this->upload($member, $commission)->assertSuccessful();
        $this->assertNotNull($commission->fresh()->receipt);
        $this->assertSame('pending-payment', $commission->fresh()->commissionStatus->slug);
    }

    public function test_a_second_salary_payment_for_the_same_month_is_refused_with_a_message(): void
    {
        $ceo = $this->person('CEO');
        $fd = $this->person('FinancialDirector');
        $employee = $this->person('AdministrativeCoordinator');
        PayFlags::set($employee, PayFlags::SALARY, true, Carbon::create(2026, 11, 1), $ceo);
        $payload = ['user_id' => $employee->id, 'month' => 11, 'year' => 2026, 'amount' => 900];

        $this->actingAs($fd)->postJson('/api/salaries', $payload)->assertCreated();
        $this->actingAs($fd)->postJson('/api/salaries', $payload + ['amount' => 950])
            ->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Já existe um pagamento de salário para este utilizador no mês/ano especificado');

        $this->assertSame(1, SalaryPayment::where('user_id', $employee->id)->count());
        $this->assertEqualsWithDelta(900.0, (float) SalaryPayment::where('user_id', $employee->id)->value('amount'), 0.001, 'the first one stands');
    }
}
