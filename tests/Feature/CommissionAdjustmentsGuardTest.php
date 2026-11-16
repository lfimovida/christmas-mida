<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionAdjustment;
use App\Models\CommissionStatus;
use App\Models\User;
use App\Services\Commissions\CommissionSummary;
use App\Services\Commissions\CommissionToDBConverter;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100964 (auditoria ronda 9) — os acertos manuais de uma comissão
 * (CommissionController add/update/deleteAdjustment) não tinham nenhum teste:
 * a recusa numa comissão «Pago», o acerto ficar preso à comissão do URL e os
 * campos gravados podiam ser apagados sem nenhum teste ficar vermelho.
 *
 * Um acerto soma ao líquido que o agente recebe; numa comissão paga muda um
 * valor que já foi transferido.
 */
class CommissionAdjustmentsGuardTest extends TestCase
{
    use RefreshDatabase;

    private const PAID_MESSAGE = 'Não é possível ajustar comissões já pagas.';

    private User $ceo;

    private User $agent;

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
        $this->agent = User::factory()->create();
        $this->agent->assignRole('Consultant');
    }

    private function commission(string $slug = 'pending-receipt', int $month = 5): Commission
    {
        return Commission::create([
            'year' => 2026,
            'month' => $month,
            'user_id' => $this->agent->id,
            'commission_status_id' => CommissionStatus::firstWhere('slug', $slug)->id,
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

    private function adjustment(Commission $commission, float $amount = 25.5): CommissionAdjustment
    {
        return CommissionAdjustment::create([
            'commission_id' => $commission->id,
            'description' => 'Correção de taxa',
            'amount' => $amount,
            'category' => 'correction',
            'created_by' => $this->ceo->id,
        ]);
    }

    // ── criar ───────────────────────────────────────────────────────────

    public function test_add_stores_the_adjustment_on_the_commission_with_its_category(): void
    {
        $commission = $this->commission();

        $this->actingAs($this->ceo)
            ->postJson("/web-api/commission/{$commission->id}/adjustments", [
                'description' => 'Prémio de campanha',
                'amount' => 40.25,
                'category' => 'bonus',
            ])
            ->assertCreated();

        $stored = CommissionAdjustment::where('commission_id', $commission->id)->sole();
        $this->assertSame('Prémio de campanha', $stored->description);
        $this->assertEquals(40.25, (float) $stored->amount);
        $this->assertSame('bonus', $stored->category, 'A categoria escolhida não foi gravada.');
        $this->assertSame($this->ceo->id, (int) $stored->created_by);
    }

    public function test_add_without_category_is_other(): void
    {
        $commission = $this->commission();

        $this->actingAs($this->ceo)
            ->postJson("/web-api/commission/{$commission->id}/adjustments", ['description' => 'Acerto', 'amount' => -10])
            ->assertCreated();

        $this->assertSame('other', CommissionAdjustment::where('commission_id', $commission->id)->sole()->category);
    }

    public function test_add_to_a_paid_commission_is_refused_and_stores_nothing(): void
    {
        $commission = $this->commission('paid');

        $this->actingAs($this->ceo)
            ->postJson("/web-api/commission/{$commission->id}/adjustments", ['description' => 'Tarde demais', 'amount' => 99])
            ->assertStatus(400)
            ->assertJson(['error' => self::PAID_MESSAGE]);

        $this->assertSame(0, CommissionAdjustment::count(), 'Um acerto entrou numa comissão já paga.');
    }

    // ── alterar ─────────────────────────────────────────────────────────

    public function test_update_changes_the_amount_and_records_who(): void
    {
        $commission = $this->commission();
        $adjustment = $this->adjustment($commission);

        $this->actingAs($this->ceo)
            ->putJson("/web-api/commission/{$commission->id}/adjustments/{$adjustment->id}", ['amount' => 12.75])
            ->assertOk();

        $fresh = $adjustment->fresh();
        $this->assertEquals(12.75, (float) $fresh->amount, 'O valor do acerto não mudou.');
        $this->assertSame('Correção de taxa', $fresh->description);
        $this->assertSame($this->ceo->id, (int) $fresh->updated_by);
    }

    public function test_update_on_a_paid_commission_is_refused_and_changes_nothing(): void
    {
        $commission = $this->commission('paid');
        $adjustment = $this->adjustment($commission);

        $this->actingAs($this->ceo)
            ->putJson("/web-api/commission/{$commission->id}/adjustments/{$adjustment->id}", ['amount' => 500])
            ->assertStatus(400)
            ->assertJson(['error' => self::PAID_MESSAGE]);

        $this->assertEquals(25.5, (float) $adjustment->fresh()->amount, 'O acerto de uma comissão paga mudou.');
    }

    /**
     * O acerto tem de pertencer à comissão do URL: senão, um URL de uma
     * comissão aberta alterava o acerto de uma comissão paga.
     */
    public function test_update_through_another_commissions_url_is_404_and_changes_nothing(): void
    {
        $paid = $this->commission('paid', 4);
        $open = $this->commission('pending-receipt', 5);
        $paidAdjustment = $this->adjustment($paid);

        $this->actingAs($this->ceo)
            ->putJson("/web-api/commission/{$open->id}/adjustments/{$paidAdjustment->id}", ['amount' => 500])
            ->assertNotFound();

        $this->assertEquals(25.5, (float) $paidAdjustment->fresh()->amount);
    }

    // ── apagar ──────────────────────────────────────────────────────────

    public function test_delete_removes_the_adjustment(): void
    {
        $commission = $this->commission();
        $adjustment = $this->adjustment($commission);

        $this->actingAs($this->ceo)
            ->deleteJson("/web-api/commission/{$commission->id}/adjustments/{$adjustment->id}")
            ->assertOk();

        $this->assertNull($adjustment->fresh());
    }

    public function test_delete_on_a_paid_commission_is_refused_and_keeps_it(): void
    {
        $commission = $this->commission('paid');
        $adjustment = $this->adjustment($commission);

        $this->actingAs($this->ceo)
            ->deleteJson("/web-api/commission/{$commission->id}/adjustments/{$adjustment->id}")
            ->assertStatus(400)
            ->assertJson(['error' => self::PAID_MESSAGE]);

        $this->assertNotNull($adjustment->fresh(), 'O acerto de uma comissão paga foi apagado.');
    }

    public function test_delete_through_another_commissions_url_is_404_and_keeps_it(): void
    {
        $paid = $this->commission('paid', 4);
        $open = $this->commission('pending-receipt', 5);
        $paidAdjustment = $this->adjustment($paid);

        $this->actingAs($this->ceo)
            ->deleteJson("/web-api/commission/{$open->id}/adjustments/{$paidAdjustment->id}")
            ->assertNotFound();

        $this->assertNotNull($paidAdjustment->fresh());
    }

    // ── regenerar o mês ─────────────────────────────────────────────────

    /**
     * Regenerar apaga a comissão e cria outra; os acertos manuais passam para
     * a nova, com os mesmos campos (senão o líquido do agente perde o acerto).
     */
    public function test_regenerating_an_open_month_carries_the_adjustments_to_the_new_commission(): void
    {
        $old = $this->commission();
        $this->adjustment($old, 25.5);
        CommissionAdjustment::create([
            'commission_id' => $old->id,
            'description' => 'Penalização',
            'amount' => -7.25,
            'category' => 'penalty',
            'created_by' => $this->ceo->id,
        ]);

        CommissionToDBConverter::saveToDatabase(
            new CommissionSummary(month: 5, year: 2026, total_api: 500, gross_commission: 123.45, net_amount: 123.45),
            $this->agent->id,
        );

        $new = Commission::where('year', 2026)->where('month', 5)->where('user_id', $this->agent->id)->sole();
        $this->assertNotSame($old->id, $new->id);
        $carried = CommissionAdjustment::where('commission_id', $new->id)->orderBy('amount')->get();
        $this->assertCount(2, $carried, 'Os acertos não passaram para a comissão regenerada.');
        $this->assertSame(['penalty', 'correction'], $carried->pluck('category')->all(), 'A categoria dos acertos perdeu-se na regeneração.');
        $this->assertEquals([-7.25, 25.5], $carried->map(fn ($a) => (float) $a->amount)->all());
        $this->assertSame(['Penalização', 'Correção de taxa'], $carried->pluck('description')->all());
        $this->assertSame([$this->ceo->id, $this->ceo->id], $carried->map(fn ($a) => (int) $a->created_by)->all());
        $this->assertSame(0, CommissionAdjustment::where('commission_id', $old->id)->count());
    }
}
