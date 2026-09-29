<?php

namespace Tests\Feature;

use App\Exceptions\CommissionMonthPaidException;
use App\Models\Commission;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\Commissions\CommissionSummary;
use App\Services\Commissions\CommissionToDBConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100421 — um mês de comissões que já foi pago NUNCA é regenerado
 * (decisão do André, 29/09; o estrago está medido em LF-100098).
 *
 * Regenerar apaga as linhas `commissions` do mês e recria-as em «Pendente de
 * Recibo»; os recibos vão com elas (ON DELETE CASCADE). Cada entrada de
 * geração é exercitada duas vezes: num mês por pagar (âncora: a regeneração
 * acontece mesmo) e num mês fechado (recusa, 0 linhas mexidas, recibo intacto).
 *
 * Mês fechado = uma comissão em «Pago»/«Pendente de Pagamento», ou com recibo.
 */
class CommissionPaidMonthLockTest extends TestCase
{
    use RefreshDatabase;

    private const YEAR = 2026;

    /** Mês fechado nos testes (maio). */
    private const PAID_MONTH = 5;

    /** Mês por pagar (junho): o vizinho imediato, para apanhar um filtro trocado. */
    private const OPEN_MONTH = 6;

    private User $ceo;

    private User $agent;

    private User $colleague;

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

        // Dois agentes sem apólices: a regeneração dá tudo a zero e APAGA a
        // linha antiga sem criar outra — é o sinal observável de que correu.
        $this->agent = User::factory()->create();
        $this->agent->assignRole('Consultant');
        $this->colleague = User::factory()->create();
        $this->colleague->assignRole('Consultant');
    }

    private function commission(User $user, int $month, string $slug = 'pending-receipt', int $year = self::YEAR): Commission
    {
        return Commission::create([
            'year' => $year,
            'month' => $month,
            'user_id' => $user->id,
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

    private function receipt(Commission $commission): CommissionReceipt
    {
        return CommissionReceipt::create([
            'commission_id' => $commission->id,
            'user_id' => $commission->user_id,
            'file_name' => 'recibo-verde.pdf',
            'path' => 'commission-receipts/recibo-verde.pdf',
            'bucket' => 'local',
        ]);
    }

    /**
     * Maio fechado pelo agente (Pago + recibo); o colega ainda tem a linha
     * por pagar no mesmo mês — é essa que uma regeneração apagaria primeiro.
     *
     * @return array{0: Commission, 1: CommissionReceipt, 2: Commission}
     */
    private function paidMay(): array
    {
        $paid = $this->commission($this->agent, self::PAID_MONTH, 'paid');
        $receipt = $this->receipt($paid);
        $open = $this->commission($this->colleague, self::PAID_MONTH);

        return [$paid, $receipt, $open];
    }

    private function assertMonthUntouched(Commission ...$rows): void
    {
        foreach ($rows as $row) {
            $now = Commission::find($row->id);
            $this->assertNotNull($now, "A comissão {$row->id} foi apagada.");
            $this->assertSame($row->commission_status_id, $now->commission_status_id);
            $this->assertSame(321.87, $now->gross_commission);
        }
        $this->assertSame(count($rows), Commission::where('year', self::YEAR)->where('month', self::PAID_MONTH)->count());
    }

    // ── Conversor (o único sítio que apaga linhas) ──────────────────────

    public function test_converter_regenerates_an_open_month_and_a_neighbour_paid_month_does_not_lock_it(): void
    {
        $this->paidMay();
        // Junho do ano anterior pago: o mês igual noutro ano também não fecha este.
        $this->receipt($this->commission($this->agent, self::OPEN_MONTH, 'paid', self::YEAR - 1));
        $old = $this->commission($this->colleague, self::OPEN_MONTH);

        CommissionToDBConverter::saveToDatabase(
            new CommissionSummary(month: self::OPEN_MONTH, year: self::YEAR, total_api: 500, gross_commission: 123.45, net_amount: 123.45),
            $this->colleague->id,
        );

        $new = Commission::where('year', self::YEAR)->where('month', self::OPEN_MONTH)->where('user_id', $this->colleague->id)->sole();
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(123.45, $new->gross_commission);
    }

    public static function closingStates(): array
    {
        return [
            'Pago sem recibo' => ['paid', false],
            'Pendente de Pagamento' => ['pending-payment', false],
            'Pendente de Recibo mas com recibo anexado' => ['pending-receipt', true],
        ];
    }

    /** @dataProvider closingStates */
    public function test_converter_refuses_a_closed_month_and_touches_nothing(string $slug, bool $withReceipt): void
    {
        $closing = $this->commission($this->agent, self::PAID_MONTH, $slug);
        $receipt = $withReceipt ? $this->receipt($closing) : null;
        $open = $this->commission($this->colleague, self::PAID_MONTH);

        try {
            CommissionToDBConverter::saveToDatabase(
                new CommissionSummary(month: self::PAID_MONTH, year: self::YEAR, total_api: 500, gross_commission: 123.45, net_amount: 123.45),
                $this->colleague->id,
            );
            $this->fail('A regeneração de um mês fechado não foi recusada.');
        } catch (CommissionMonthPaidException $e) {
            $this->assertStringContainsString('05/2026', $e->getMessage());
        }

        $this->assertMonthUntouched($closing, $open);
        if ($receipt) {
            $this->assertTrue(CommissionReceipt::whereKey($receipt->id)->exists());
        }
    }

    // ── Página «Gerar comissões» (POST gerar-post) ──────────────────────

    public function test_web_generate_regenerates_an_open_month(): void
    {
        $this->paidMay();
        $old = $this->commission($this->colleague, self::OPEN_MONTH);

        $this->actingAs($this->ceo)
            ->postJson(route('commissions.generate-post'), ['month' => self::OPEN_MONTH, 'year' => self::YEAR])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertFalse(Commission::whereKey($old->id)->exists(), 'A geração de um mês por pagar deixou de regenerar.');
    }

    public function test_web_generate_refuses_a_paid_month_even_when_published(): void
    {
        [$paid, $receipt, $open] = $this->paidMay();
        // Publicado E pago: a mensagem tem de ser a do pago — despublicar não abre este mês.
        GeneralSetting::publishCommissionMonth(self::YEAR, self::PAID_MONTH);

        $this->actingAs($this->ceo)
            ->postJson(route('commissions.generate-post'), ['month' => self::PAID_MONTH, 'year' => self::YEAR])
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', CommissionMonthPaidException::messageFor(self::YEAR, self::PAID_MONTH));

        $this->assertMonthUntouched($paid, $open);
        $this->assertTrue(CommissionReceipt::whereKey($receipt->id)->exists());
    }

    public function test_generate_page_lists_paid_months_only(): void
    {
        $this->paidMay();
        $this->commission($this->colleague, self::OPEN_MONTH);

        $this->actingAs($this->ceo)
            ->get(route('commissions.generate'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Commissions/Generate')
                ->where('paidMonths', [['year' => self::YEAR, 'month' => self::PAID_MONTH]]));
    }

    // ── API de um utilizador (POST /api/generate/comission) ─────────────

    public function test_single_user_generate_regenerates_an_open_month(): void
    {
        $this->paidMay();
        $old = $this->commission($this->colleague, self::OPEN_MONTH);

        $this->actingAs($this->ceo)
            ->postJson(route('generate-commission'), ['month' => self::OPEN_MONTH, 'year' => self::YEAR, 'user_id' => $this->colleague->id])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertFalse(Commission::whereKey($old->id)->exists());
    }

    public function test_single_user_generate_refuses_a_paid_month_for_any_user(): void
    {
        [$paid, $receipt, $open] = $this->paidMay();

        // O pedido é para o colega, cuja linha ainda está por pagar: o mês está fechado na mesma.
        $this->actingAs($this->ceo)
            ->postJson(route('generate-commission'), ['month' => self::PAID_MONTH, 'year' => self::YEAR, 'user_id' => $this->colleague->id])
            ->assertStatus(422)
            ->assertJsonPath('message', CommissionMonthPaidException::messageFor(self::YEAR, self::PAID_MONTH));

        $this->assertMonthUntouched($paid, $open);
        $this->assertTrue(CommissionReceipt::whereKey($receipt->id)->exists());
    }

    // ── Comando artisan ─────────────────────────────────────────────────

    public function test_command_regenerates_an_open_month(): void
    {
        $this->paidMay();
        $old = $this->commission($this->colleague, self::OPEN_MONTH);

        $this->artisan('commission:generate-from-files', ['month' => self::OPEN_MONTH, 'year' => self::YEAR])
            ->assertExitCode(0);

        $this->assertFalse(Commission::whereKey($old->id)->exists());
    }

    public function test_command_refuses_a_paid_month(): void
    {
        [$paid, $receipt, $open] = $this->paidMay();

        $this->artisan('commission:generate-from-files', ['month' => self::PAID_MONTH, 'year' => self::YEAR])
            ->expectsOutput(CommissionMonthPaidException::messageFor(self::YEAR, self::PAID_MONTH))
            ->assertExitCode(1);

        $this->assertMonthUntouched($paid, $open);
        $this->assertTrue(CommissionReceipt::whereKey($receipt->id)->exists());
    }

    public function test_command_dry_run_also_refuses_a_paid_month(): void
    {
        [$paid, $receipt, $open] = $this->paidMay();

        // O dry-run importa ficheiros para o mês: também não entra.
        $this->artisan('commission:generate-from-files', ['month' => self::PAID_MONTH, 'year' => self::YEAR, '--dry-run' => true])
            ->expectsOutput(CommissionMonthPaidException::messageFor(self::YEAR, self::PAID_MONTH))
            ->assertExitCode(1);

        $this->assertMonthUntouched($paid, $open);
        $this->assertTrue(CommissionReceipt::whereKey($receipt->id)->exists());
    }
}
