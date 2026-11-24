<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\CommissionStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LF-100957: «Marcar várias como pagas» (bulk-mark-paid) with two or more
 * commissions. The controller read commissionStatus without eager-loading it;
 * outside production preventLazyLoading turned that into a 500 and the batch
 * rolled back. Fails before the fix.
 */
class CommissionBulkMarkPaidTest extends TestCase
{
    use RefreshDatabase;

    private User $fd;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        $this->seed(RolesSeeder::class);
        $this->seed(CommissionStatusSeeder::class);

        $this->fd = User::factory()->create(['email_verified_at' => now()]);
        $this->fd->assignRole('FinancialDirector');
        $this->agent = User::factory()->create(['email_verified_at' => now()]);
        $this->agent->assignRole('Consultant');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function statusId(string $slug): int
    {
        return CommissionStatus::where('slug', $slug)->value('id');
    }

    private function commission(string $slug, int $month = 6): Commission
    {
        return Commission::create([
            'year' => 2026,
            'month' => $month,
            'user_id' => $this->agent->id,
            'commission_status_id' => $this->statusId($slug),
            'total_api' => 1000,
            'gross_commission' => 321.87,
            'retention_fund' => 0,
            'net_amount' => 321.87,
            'commission_refund_total' => 0,
            'total_charged' => 0,
            'cancellation_debt_created' => 0,
            'cancellation_debt_deducted' => 0,
        ]);
    }

    private function receipt(Commission $commission, array $extra = []): CommissionReceipt
    {
        return CommissionReceipt::create(array_merge([
            'commission_id' => $commission->id,
            'user_id' => $commission->user_id,
            'file_name' => 'recibo-verde.pdf',
            'path' => 'commission-receipts/recibo-verde.pdf',
            'bucket' => 'local',
        ], $extra));
    }

    private function slugOf(Commission $commission): string
    {
        return $commission->fresh()->commissionStatus->slug;
    }

    // ── Marcar várias como pagas ────────────────────────────────────────

    public function test_bulk_mark_paid_pays_every_commission_with_a_receipt_and_skips_the_rest(): void
    {
        $a = $this->commission('pending-payment', 4);
        $b = $this->commission('pending-payment', 5);
        $noReceipt = $this->commission('pending-receipt', 6);
        $ra = $this->receipt($a);
        $rb = $this->receipt($b);

        $this->actingAs($this->fd)
            ->postJson('/api/commissions/bulk-mark-paid', ['commission_ids' => [$a->id, $b->id, $noReceipt->id]])
            ->assertOk()
            ->assertJsonPath('success_count', 2)
            ->assertJsonPath('failed_count', 1);

        $this->assertSame('paid', $this->slugOf($a));
        $this->assertSame('paid', $this->slugOf($b));
        $this->assertSame('pending-receipt', $this->slugOf($noReceipt));
        foreach ([$ra, $rb] as $receipt) {
            $receipt->refresh();
            $this->assertTrue($receipt->is_paid);
            $this->assertSame($this->fd->id, (int) $receipt->paid_by);
        }
    }
}
