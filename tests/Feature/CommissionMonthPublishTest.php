<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionAdjustment;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * LF-100964 (auditoria ronda 9) — publicar/despublicar um mês de comissões e
 * as listas da página «Comissões geradas»: o interruptor, o aviso à equipa
 * só ao publicar e só desse mês, o registo dos meses publicados
 * (GeneralSetting) e os totais por mês não tinham teste que os segurasse;
 * os testes existentes só publicavam por baixo (GeneralSetting) ou viam o
 * papel de quem chama.
 */
class CommissionMonthPublishTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;

    private int $notices = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        foreach ([
            'pending-receipt' => 'Pendente de Recibo',
            'pending-payment' => 'Pendente de Pagamento',
            'paid' => 'Pago',
        ] as $slug => $name) {
            CommissionStatus::firstWhere('slug', $slug) ?? CommissionStatus::forceCreate(['name' => $name, 'slug' => $slug]);
        }

        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');

        Log::listen(function (MessageLogged $event) {
            if (str_contains($event->message, "'commission_generated' not found")) {
                $this->notices++;
            }
        });
    }

    private function commission(int $year, int $month, float $net = 321.87, string $slug = 'pending-receipt'): Commission
    {
        $agent = User::factory()->create();
        $agent->assignRole('Consultant');

        return Commission::create([
            'year' => $year,
            'month' => $month,
            'user_id' => $agent->id,
            'commission_status_id' => CommissionStatus::firstWhere('slug', $slug)->id,
            'total_api' => 1000,
            'gross_commission' => $net,
            'retention_fund' => 0,
            'net_amount' => $net,
            'commission_refund_total' => 0,
            'total_charged' => 0,
            'cancellation_debt_created' => 0,
            'cancellation_debt_deducted' => 0,
        ]);
    }

    private function toggle(int $year, int $month)
    {
        return $this->actingAs($this->ceo)->postJson("/web-api/commission-publish/{$year}/{$month}");
    }

    /**
     * Sem tipo de email configurado, EmailNotificationService regista o
     * aviso com a chave do tipo: conta os avisos de «comissões publicadas».
     */
    private function assertCommissionNoticesSent(int $times): void
    {
        $this->assertSame($times, $this->notices, 'Número de avisos «comissões publicadas» errado.');
    }

    // ── o interruptor ───────────────────────────────────────────────────

    public function test_toggle_publishes_then_unpublishes_the_month(): void
    {
        $this->commission(2026, 5);

        $this->toggle(2026, 5)->assertOk()->assertJson(['success' => true, 'year' => 2026, 'month' => 5, 'published' => true]);
        $this->assertTrue(GeneralSetting::isCommissionMonthPublished(2026, 5));

        $this->toggle(2026, 5)->assertOk()->assertJson(['published' => false]);
        $this->assertFalse(GeneralSetting::isCommissionMonthPublished(2026, 5), 'O segundo clique não despublicou o mês.');
    }

    public function test_publishing_notifies_each_commission_of_that_month_only(): void
    {
        $this->commission(2026, 5);
        $this->commission(2026, 5);
        $this->commission(2026, 6);
        $this->commission(2025, 5);
        $this->notices = 0;

        $this->toggle(2026, 5)->assertOk()->assertJson(['published' => true]);

        $this->assertCommissionNoticesSent(2);
    }

    public function test_unpublishing_notifies_nobody(): void
    {
        $this->commission(2026, 5);
        GeneralSetting::publishCommissionMonth(2026, 5);
        $this->notices = 0;

        $this->toggle(2026, 5)->assertOk()->assertJson(['published' => false]);

        $this->assertCommissionNoticesSent(0);
    }

    // ── registo dos meses publicados (GeneralSetting) ───────────────────

    public function test_publishing_twice_keeps_one_entry(): void
    {
        GeneralSetting::publishCommissionMonth(2026, 5);
        GeneralSetting::publishCommissionMonth(2026, 5);

        $this->assertCount(1, GeneralSetting::getPublishedCommissionMonths());
    }

    /** O mesmo mês de outro ano é outro mês: nem conta como publicado, nem sai ao despublicar. */
    public function test_the_year_is_part_of_the_published_month(): void
    {
        GeneralSetting::publishCommissionMonth(2025, 5);

        $this->assertFalse(GeneralSetting::isCommissionMonthPublished(2026, 5), 'Maio de 2025 publicado fez maio de 2026 publicado.');

        GeneralSetting::publishCommissionMonth(2026, 5);
        GeneralSetting::unpublishCommissionMonth(2026, 5);

        $this->assertTrue(GeneralSetting::isCommissionMonthPublished(2025, 5), 'Despublicar maio de 2026 despublicou maio de 2025.');
        $this->assertFalse(GeneralSetting::isCommissionMonthPublished(2026, 5));
    }

    // ── listas da página «Comissões geradas» ────────────────────────────

    public function test_month_list_sums_the_net_and_shows_the_published_flag(): void
    {
        $this->commission(2026, 5, 100.25);
        $this->commission(2026, 5, 200.50);
        $this->commission(2026, 6, 50);
        GeneralSetting::publishCommissionMonth(2026, 5);

        $months = collect($this->actingAs($this->ceo)->getJson('/web-api/commission-months')->assertOk()->json('months'))
            ->keyBy(fn ($m) => "{$m['year']}-{$m['month']}");

        $this->assertSame(2, $months['2026-5']['total']);
        $this->assertEqualsWithDelta(300.75, $months['2026-5']['net_total'], 0.001, 'O total do mês não é a soma dos líquidos.');
        $this->assertTrue($months['2026-5']['published']);
        $this->assertFalse($months['2026-6']['published']);
    }

    public function test_commission_list_is_that_month_only_with_adjustments_in_the_net(): void
    {
        $may = $this->commission(2026, 5, 300);
        $this->commission(2026, 6, 999);
        CommissionAdjustment::create(['commission_id' => $may->id, 'description' => 'Bónus', 'amount' => 20.5, 'category' => 'bonus', 'created_by' => $this->ceo->id]);

        $list = $this->actingAs($this->ceo)->getJson('/web-api/commission-list?year=2026&month=5')->assertOk()->json('commissions');

        $this->assertCount(1, $list, 'A lista de maio trouxe comissões de outro mês.');
        $this->assertSame($may->id, $list[0]['id']);
        $this->assertEqualsWithDelta(320.5, $list[0]['net_amount'], 0.001, 'O acerto não entrou no líquido da lista.');
    }

    /** Dois agentes pagos no mesmo mês: o mês aparece uma vez na página «Gerar comissões». */
    public function test_paid_months_lists_each_month_once(): void
    {
        $this->commission(2026, 5, 100, 'paid');
        $withReceipt = $this->commission(2026, 5, 100);
        CommissionReceipt::create([
            'commission_id' => $withReceipt->id,
            'user_id' => $withReceipt->user_id,
            'file_name' => 'recibo.pdf',
            'path' => 'commission-receipts/recibo.pdf',
            'bucket' => 'local',
        ]);

        $this->actingAs($this->ceo)
            ->get(route('commissions.generate'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('paidMonths', [['year' => 2026, 'month' => 5]]));
    }
}
