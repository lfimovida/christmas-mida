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
 * LF-100954 (auditoria de testes, ronda 8): o caminho feliz de «Marcar como
 * paga», «Marcar como não paga» e «Marcar várias como pagas». Os testes que
 * existiam só cobriam quem é recusado (WriteRouteRoleEnforcementTest) e o mês
 * fechado; com o recibo deixado por marcar (is_paid/paid_at/paid_by), o
 * «não paga» a voltar ao estado errado ou o carregamento a mexer no estado de
 * uma comissão que não está «Pendente de Recibo», a suite ficava verde. Cada teste cai com a respetiva mutação
 * (/root/Shared/lf-team/audit8/mutants8.py).
 */
class CommissionReceiptPaymentFlowTest extends TestCase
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

    // ── Marcar como paga ────────────────────────────────────────────────

    public function test_mark_paid_without_a_receipt_is_refused_and_changes_nothing(): void
    {
        $commission = $this->commission('pending-payment');

        $this->actingAs($this->fd)
            ->postJson("/api/commissions/{$commission->id}/mark-paid")
            ->assertStatus(400)
            ->assertJsonPath('message', 'É necessário carregar o recibo antes de marcar como paga.');

        $this->assertSame('pending-payment', $this->slugOf($commission));
    }

    public function test_mark_paid_records_who_paid_and_when_on_the_receipt(): void
    {
        Carbon::setTestNow('2026-07-03 10:15:00');
        $commission = $this->commission('pending-payment');
        $receipt = $this->receipt($commission);

        $this->actingAs($this->fd)
            ->postJson("/api/commissions/{$commission->id}/mark-paid")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame('paid', $this->slugOf($commission));
        $receipt->refresh();
        $this->assertTrue($receipt->is_paid);
        $this->assertSame($this->fd->id, (int) $receipt->paid_by);
        $this->assertNotNull($receipt->paid_at);
        $this->assertSame('2026-07-03 10:15:00', $receipt->paid_at->format('Y-m-d H:i:s'));
    }

    // ── Marcar como não paga ────────────────────────────────────────────

    public function test_mark_unpaid_returns_to_pending_payment_and_clears_the_payment_on_the_receipt(): void
    {
        $commission = $this->commission('paid');
        $receipt = $this->receipt($commission, ['is_paid' => true, 'paid_at' => now(), 'paid_by' => $this->fd->id]);

        $this->actingAs($this->fd)
            ->postJson("/api/commissions/{$commission->id}/mark-unpaid")
            ->assertOk()
            ->assertJsonPath('success', true);

        // «Pendente de Pagamento», não «Pendente de Recibo»: o recibo continua lá.
        $this->assertSame('pending-payment', $this->slugOf($commission));
        $receipt->refresh();
        $this->assertFalse($receipt->is_paid);
        $this->assertNull($receipt->paid_at);
        $this->assertNull($receipt->paid_by);
    }

    // ── Carregar o recibo ───────────────────────────────────────────────

    public function test_uploading_the_receipt_moves_pending_receipt_to_pending_payment(): void
    {
        Storage::fake('private');
        $commission = $this->commission('pending-receipt');

        $this->actingAs($this->agent)
            ->post("/api/commissions/{$commission->id}/receipt", [
                'file' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf'),
            ])
            ->assertOk();

        $this->assertSame('pending-payment', $this->slugOf($commission));
    }

    /** Só «Pendente de Recibo» avança: uma comissão cancelada fica cancelada. */
    public function test_uploading_a_receipt_on_a_cancelled_commission_keeps_it_cancelled(): void
    {
        Storage::fake('private');
        $commission = $this->commission('cancelled');

        $this->actingAs($this->agent)
            ->post("/api/commissions/{$commission->id}/receipt", [
                'file' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf'),
            ])
            ->assertOk();

        $this->assertSame('recibo.pdf', $commission->fresh()->receipt?->file_name);
        $this->assertSame('cancelled', $this->slugOf($commission));
    }

    public function test_deleting_the_receipt_returns_the_commission_to_pending_receipt(): void
    {
        $commission = $this->commission('pending-payment');
        $receipt = $this->receipt($commission);

        $this->actingAs($this->agent)
            ->deleteJson("/api/commissions/{$commission->id}/receipt")
            ->assertOk();

        $this->assertFalse(CommissionReceipt::whereKey($receipt->id)->exists());
        $this->assertSame('pending-receipt', $this->slugOf($commission));
    }

    public function test_a_paid_commissions_receipt_cannot_be_replaced(): void
    {
        Storage::fake('private');
        $commission = $this->commission('paid');
        $receipt = $this->receipt($commission, ['is_paid' => true, 'paid_at' => now(), 'paid_by' => $this->fd->id]);

        $this->actingAs($this->agent)
            ->post("/api/commissions/{$commission->id}/receipt", [
                'file' => UploadedFile::fake()->create('outro.pdf', 10, 'application/pdf'),
            ])
            ->assertStatus(400)
            ->assertJsonPath('message', 'Não é possível editar o recibo de uma comissão já paga.');

        $this->assertSame('recibo-verde.pdf', $receipt->fresh()->file_name);
        $this->assertSame('paid', $this->slugOf($commission));
    }
}
