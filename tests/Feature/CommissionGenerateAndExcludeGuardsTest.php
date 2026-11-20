<?php

namespace Tests\Feature;

use App\Exceptions\CommissionMonthPaidException;
use App\Models\Commission;
use App\Models\CommissionPolicy;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100964 (auditoria ronda 9) — guardas que nenhum teste segurava:
 *  - gerar comissões (página e API de um utilizador) num mês PUBLICADO é
 *    recusado com «Despublique o mês primeiro»; os testes existentes só
 *    viam a recusa do comando artisan;
 *  - na API de um utilizador, um mês pago E publicado responde com a
 *    mensagem do pago (despublicar não abre esse mês), como a página;
 *  - excluir uma linha de detalhe grava quem excluiu e porquê.
 */
class CommissionGenerateAndExcludeGuardsTest extends TestCase
{
    use RefreshDatabase;

    private const YEAR = 2026;

    private const MONTH = 6;

    private const WEB_PUBLISHED_MESSAGE = 'Não é possível regenerar comissões já publicadas. Despublique o mês primeiro em "Comissões geradas".';

    private const API_PUBLISHED_MESSAGE = 'Não é possível regenerar comissões já publicadas. Despublique o mês primeiro.';

    private User $ceo;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'FinancialDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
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

    private function commission(string $slug = 'pending-receipt'): Commission
    {
        return Commission::create([
            'year' => self::YEAR,
            'month' => self::MONTH,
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

    // ── gerar num mês publicado ─────────────────────────────────────────

    public function test_web_generate_refuses_a_published_open_month_and_keeps_it(): void
    {
        $open = $this->commission();
        GeneralSetting::publishCommissionMonth(self::YEAR, self::MONTH);

        $this->actingAs($this->ceo)
            ->postJson(route('commissions.generate-post'), ['month' => self::MONTH, 'year' => self::YEAR])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', self::WEB_PUBLISHED_MESSAGE);

        $this->assertTrue(Commission::whereKey($open->id)->exists(), 'Um mês publicado foi regenerado pela página.');
    }

    public function test_single_user_generate_refuses_a_published_open_month_and_keeps_it(): void
    {
        $open = $this->commission();
        GeneralSetting::publishCommissionMonth(self::YEAR, self::MONTH);

        $this->actingAs($this->ceo)
            ->postJson(route('generate-commission'), ['month' => self::MONTH, 'year' => self::YEAR, 'user_id' => $this->agent->id])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', self::API_PUBLISHED_MESSAGE);

        $this->assertTrue(Commission::whereKey($open->id)->exists(), 'Um mês publicado foi regenerado pela API.');
    }

    public function test_single_user_generate_on_a_paid_and_published_month_says_paid(): void
    {
        $paid = $this->commission('paid');
        GeneralSetting::publishCommissionMonth(self::YEAR, self::MONTH);

        $this->actingAs($this->ceo)
            ->postJson(route('generate-commission'), ['month' => self::MONTH, 'year' => self::YEAR, 'user_id' => $this->agent->id])
            ->assertStatus(422)
            ->assertJsonPath('message', CommissionMonthPaidException::messageFor(self::YEAR, self::MONTH));

        $this->assertTrue(Commission::whereKey($paid->id)->exists());
    }

    // ── excluir uma linha de detalhe ────────────────────────────────────

    public function test_excluding_a_line_records_who_and_why(): void
    {
        $row = CommissionPolicy::create([
            'commission_id' => $this->commission()->id,
            'status' => 'A',
            'type' => 'P',
            'policy_number' => '07/123456',
            'start_date' => '2026-04-10',
            'nif' => '123456789',
            'insurance_type' => 'VH',
            'payment_splitting' => 'Mensal',
            'total_api' => 1000,
            'total_commission' => 87.65,
            'charged_base_ammount' => 100,
            'base_api' => 1000,
            'base_rate' => 0.1,
            'base_commission' => 87.65,
            'charged_complementary_ammount' => 0,
            'complementary_api' => 0,
            'complementary_rate' => 0,
            'complementary_commission' => 0,
            'user_id' => $this->agent->id,
        ]);

        $this->actingAs($this->ceo)
            ->postJson("/web-api/commission-policy/{$row->id}/exclude", ['reason' => 'Apólice anulada pela seguradora'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $fresh = $row->fresh();
        $this->assertNotNull($fresh->excluded_at);
        $this->assertSame($this->ceo->id, (int) $fresh->excluded_by, 'Não ficou registado quem excluiu a linha.');
        $this->assertSame('Apólice anulada pela seguradora', $fresh->exclusion_reason, 'O motivo da exclusão perdeu-se.');
    }
}
