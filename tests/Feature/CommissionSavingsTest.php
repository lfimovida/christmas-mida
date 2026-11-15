<?php

namespace Tests\Feature;

use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\CommissionAdjustment;
use App\Models\CommissionStatus;
use App\Models\User;
use App\Support\RetentionFund;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * LF-1651 — «Comissões a guardar»: em atraso (falta recibo / por pagar /
 * crédito de abertura) e fundo de retenção dos cancelados, por pessoa e no
 * total, acumulado até ao mês escolhido. Só CEO e Direção Financeira.
 */
class CommissionSavingsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, int> */
    private array $status = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        foreach (['pending-receipt' => 'Pendente de Recibo', 'pending-payment' => 'Pendente de Pagamento', 'paid' => 'Pago', 'cancelled' => 'Cancelado'] as $slug => $name) {
            $s = CommissionStatus::where('slug', $slug)->first();
            if (! $s) {
                $s = new CommissionStatus();
                $s->forceFill(['slug' => $slug, 'name' => $name])->save();
            }
            $this->status[$slug] = $s->id;
        }
    }

    private function user(string $role, array $attributes = []): User
    {
        $u = User::factory()->create(['email_verified_at' => now()] + $attributes);
        $u->assignRole($role);

        return $u->fresh();
    }

    private function statement(User $user, int $year, int $month, string $slug, float $net, float $retention = 0): Commission
    {
        return Commission::create([
            'user_id' => $user->id,
            'year' => $year,
            'month' => $month,
            'commission_status_id' => $this->status[$slug],
            'total_api' => 0,
            'gross_commission' => $net,
            'retention_fund' => $retention,
            'net_amount' => $net,
        ]);
    }

    private function ledger(User $user, string $type, float $amount, ?Commission $commission = null): void
    {
        CancellationDebtBalance::create([
            'user_id' => $user->id,
            'entry_type' => $type,
            'amount' => $amount,
            'balance_after' => $amount,
            'description' => 'teste',
            'commission_id' => $commission?->id,
        ]);
    }

    /** Cenário de duas pessoas, setembro e outubro de 2026. */
    private function scenario(): array
    {
        $a = $this->user('Consultant', ['agent_code' => '1022', 'opening_retention_fund' => 100]);
        $b = $this->user('Consultant', ['agent_code' => '1027']);

        // A: setembro falta recibo (200 + acerto 15), outubro recibo entregue (50).
        $sep = $this->statement($a, 2026, 9, 'pending-receipt', 200, 10);
        CommissionAdjustment::create(['commission_id' => $sep->id, 'description' => 'acerto', 'amount' => 15, 'category' => 'correction', 'created_by' => $a->id]);
        $this->statement($a, 2026, 10, 'pending-payment', 50, 5);
        // Um extrato pago nunca conta como em atraso, mas a retenção dele conta.
        $this->statement($a, 2026, 8, 'paid', 999, 20);
        // Crédito de antes da plataforma: a empresa deve 398,49 ao consultor.
        $this->ledger($a, 'imported', -398.49);

        // B: só dívida real de cancelados (importada) e uma gerada em outubro.
        $octB = $this->statement($b, 2026, 10, 'paid', 0, 0);
        $this->ledger($b, 'imported', 248.82);
        $this->ledger($b, 'debt_created', 30, $octB);

        return [$a, $b];
    }

    private function rowFor(array $rows, User $u): array
    {
        return collect($rows)->firstWhere('user_id', $u->id);
    }

    public function test_per_person_and_global_sums_per_status_with_opening_credit(): void
    {
        [$a, $b] = $this->scenario();

        $this->actingAs($this->user('CEO'))
            ->get(route('commissions.savings', ['mes' => '2026-10']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->component('Comissoes/AGuardar')
                ->where('month', '2026-10')
                ->where('rows', function ($rows) use ($a, $b) {
                    $rows = collect($rows)->all();
                    $ra = $this->rowFor($rows, $a);
                    $rb = $this->rowFor($rows, $b);
                    $this->assertEquals(215.0, $ra['pending_receipt']);
                    $this->assertEquals(50.0, $ra['pending_payment']);
                    $this->assertEquals(398.49, $ra['opening_credit']);
                    $this->assertEquals(663.49, $ra['overdue_total']);
                    $this->assertEquals(135.0, $ra['retention_fund']); // 100 + 20 + 10 + 5
                    $this->assertEquals(798.49, $ra['to_keep']);
                    $this->assertEquals(0.0, $ra['cancellation_debt']);
                    $this->assertEquals(['2026-09' => 215.0, '2026-10' => 50.0], collect($ra['months'])->all());
                    // A dívida real fica à parte e não entra no total a guardar.
                    $this->assertEquals(278.82, $rb['cancellation_debt']);
                    $this->assertEquals(0.0, $rb['overdue_total']);
                    $this->assertEquals(0.0, $rb['to_keep']);

                    return true;
                })
                ->where('totals.pending_receipt', 215)
                ->where('totals.pending_payment', 50)
                ->where('totals.opening_credit', 398.49)
                ->where('totals.overdue_total', 663.49)
                ->where('totals.retention_fund', 135)
                ->where('totals.to_keep', 798.49)
                ->where('totals.cancellation_debt', 278.82)
                ->where('totals.people', 2));
    }

    public function test_figures_are_accumulated_up_to_the_chosen_month(): void
    {
        [$a, $b] = $this->scenario();

        $this->actingAs($this->user('FinancialDirector'))
            ->get(route('commissions.savings', ['mes' => '2026-09']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('month', '2026-09')
                // Outubro fica de fora: o recibo entregue (50), a retenção (5)
                // e a dívida gerada em outubro (30). O crédito é anterior à
                // plataforma e entra sempre.
                ->where('totals.pending_receipt', 215)
                ->where('totals.pending_payment', 0)
                ->where('totals.overdue_total', 613.49)
                ->where('totals.retention_fund', 130)
                ->where('totals.cancellation_debt', 248.82)
                ->where('series', function ($series) {
                    $series = collect($series)->keyBy('period');
                    $this->assertCount(12, $series);
                    $this->assertEquals(613.49, $series['2026-09']['overdue_total']);
                    // Agosto: só o crédito (o extrato de agosto está pago).
                    $this->assertEquals(398.49, $series['2026-08']['overdue_total']);
                    $this->assertEquals(120.0, $series['2026-08']['retention_fund']);

                    return true;
                }));
    }

    public function test_default_month_is_the_last_with_statements(): void
    {
        $this->scenario();

        $this->actingAs($this->user('CEO'))
            ->get(route('commissions.savings'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('month', '2026-10'));
    }

    public function test_retention_formula_is_shared_with_the_cancellation_debt_summary(): void
    {
        [$a] = $this->scenario();
        $ceo = $this->user('CEO');

        $summary = $this->actingAs($ceo)->getJson(route('cancellation-debt.summary', $a))->assertOk()->json('retention_fund');
        $this->assertEquals(135.0, $summary);
        $this->assertEquals($summary, round(RetentionFund::forUser($a), 2));
        $this->assertEquals($summary, round(RetentionFund::byUser()[$a->id], 2));

        $this->actingAs($ceo)
            ->get(route('commissions.savings', ['mes' => '2026-10']))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('rows', fn ($rows) => $this->rowFor(collect($rows)->all(), $a)['retention_fund'] == $summary));
    }

    public function test_opening_credit_does_not_change_the_clamped_debt_balance(): void
    {
        [$a] = $this->scenario();

        // latestBalanceFor() e quem o lê ficam como estavam: o crédito não é dívida.
        $this->assertSame(0.0, CancellationDebtBalance::latestBalanceFor($a->id));
    }

    public function test_only_ceo_and_financial_director_can_open_it(): void
    {
        foreach (['CEO', 'FinancialDirector'] as $role) {
            $u = $this->user($role);
            $this->actingAs($u)->get(route('commissions.savings'))->assertOk();
            $this->actingAs($u)->get(route('commissions.savings.export'))->assertOk();
        }

        foreach (['Consultant', 'Coordinator', 'NationalCoordinator', 'TeamDirector', 'OperationsDirector'] as $role) {
            $u = $this->user($role);
            // O `role:` manda para a página inicial (403 só em pedidos JSON).
            $this->actingAs($u)->get(route('commissions.savings'))->assertRedirect(route('homepage'));
            $this->actingAs($u)->get(route('commissions.savings.export'))->assertRedirect(route('homepage'));
            $this->actingAs($u)->getJson(route('commissions.savings'))->assertForbidden();
        }
    }

    public function test_the_financial_page_links_to_it_only_for_who_the_route_lets_in(): void
    {
        $this->actingAs($this->user('FinancialDirector'))
            ->get(route('commissions.financial'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('canOpenCommissionSavings', true));

        $this->actingAs($this->user('Consultant'))
            ->get(route('comissoes'))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('canOpenCommissionSavings', false));
    }

    public function test_export_contains_the_same_totals_as_the_page(): void
    {
        $this->scenario();

        $response = $this->actingAs($this->user('CEO'))->get(route('commissions.savings.export', ['mes' => '2026-10']));
        $response->assertOk();
        $this->assertStringContainsString('comissoes-a-guardar-2026-10.xlsx', (string) $response->headers->get('content-disposition'));

        $path = tempnam(sys_get_temp_dir(), 'lf1651') . '.xlsx';
        file_put_contents($path, $response->streamedContent());
        $book = IOFactory::load($path);
        @unlink($path);

        $sheet = $book->getSheetByName('Por pessoa')->toArray(null, false, false, false);
        $total = collect($sheet)->first(fn ($r) => ($r[1] ?? null) === 'TOTAL');
        $this->assertNotNull($total);
        // Falta recibo, por pagar, crédito, em atraso, fundo, a guardar, dívida.
        $this->assertEquals([215, 50, 398.49, 663.49, 135, 798.49, 278.82], array_map('floatval', array_slice($total, 2, 7)));

        $people = collect($sheet)->filter(fn ($r) => in_array((string) ($r[0] ?? ''), ['1022', '1027'], true));
        $this->assertCount(2, $people);

        $series = $book->getSheetByName('Acumulado por mês')->toArray(null, false, false, false);
        // A 1.ª linha avisa que a série é recalculada com o estado de hoje.
        $this->assertSame(\App\Http\Controllers\CommissionSavingsController::SERIES_CAVEAT, $series[0][0]);
        $oct = collect($series)->first(fn ($r) => ($r[0] ?? null) === '2026-10');
        $this->assertEquals(798.49, (float) $oct[3]);
    }

    public function test_a_name_starting_with_equals_is_exported_as_text(): void
    {
        $u = $this->user('Consultant', ['name' => '=1+1', 'agent_code' => '1999']);
        $this->statement($u, 2026, 10, 'pending-receipt', 10);

        $response = $this->actingAs($this->user('CEO'))->get(route('commissions.savings.export', ['mes' => '2026-10']));
        $path = tempnam(sys_get_temp_dir(), 'lf1651') . '.xlsx';
        file_put_contents($path, $response->streamedContent());
        $cell = IOFactory::load($path)->getSheetByName('Por pessoa')->getCell('B4');
        @unlink($path);

        $this->assertSame('=1+1', $cell->getValue());
        $this->assertFalse($cell->isFormula());
    }

    public function test_the_monthly_series_says_it_is_recalculated_with_todays_status(): void
    {
        $this->scenario();

        $this->actingAs($this->user('CEO'))
            ->get(route('commissions.savings', ['mes' => '2026-10']))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('seriesCaveat', fn ($c) => str_contains($c, 'estado de pagamento de hoje'))
                ->where('today', now()->format('d/m/Y')));
    }

    public function test_open_debt_never_goes_below_zero(): void
    {
        $u = $this->user('Consultant', ['agent_code' => '1500']);
        $this->statement($u, (int) now()->format('Y'), (int) now()->format('n'), 'pending-receipt', 40);
        // Abate maior do que a dívida (dados à mão): o livro corta a 0, aqui também.
        $this->ledger($u, 'imported', 10);
        $this->ledger($u, 'manual_recovery', -50);

        $this->actingAs($this->user('CEO'))
            ->get(route('commissions.savings', ['mes' => now()->format('Y-m')]))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('totals.cancellation_debt', 0)
                ->where('rows', fn ($rows) => $this->rowFor(collect($rows)->all(), $u)['cancellation_debt'] == 0
                    && $this->rowFor(collect($rows)->all(), $u)['to_keep'] == 40));
    }

    public function test_new_debt_after_excess_recovery_matches_the_ledger_and_export(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 10));
        $u = $this->user('Consultant', ['agent_code' => '1501']);

        // Saldo inicial corrigido de 100 para 50, mantendo o abate de 100.
        $this->ledger($u, 'imported', 50);
        $this->ledger($u, 'manual_recovery', -100);
        $this->ledger($u, 'debt_created', 30);
        CancellationDebtBalance::recalculateBalancesFor($u->id);

        $this->assertSame(30.0, CancellationDebtBalance::latestBalanceFor($u->id));

        $ceo = $this->user('CEO');
        $this->actingAs($ceo)
            ->get(route('commissions.savings', ['mes' => '2026-11']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('totals.cancellation_debt', 30)
                ->where('totals.to_keep', 0)
                ->where('rows', fn ($rows) =>
                    $this->rowFor(collect($rows)->all(), $u)['cancellation_debt'] == 30)
                ->where('series', function ($series) {
                    $series = collect($series)->keyBy('period');
                    $this->assertEquals(50.0, $series['2026-10']['cancellation_debt']);
                    $this->assertEquals(30.0, $series['2026-11']['cancellation_debt']);

                    return true;
                }));

        $response = $this->actingAs($ceo)
            ->get(route('commissions.savings.export', ['mes' => '2026-11']))
            ->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'lf1651');
        try {
            file_put_contents($path, $response->streamedContent());
            $book = IOFactory::load($path);
            $sheet = $book->getSheetByName('Por pessoa')->toArray(null, false, false, false);
            $person = collect($sheet)->first(fn ($r) => ($r[0] ?? null) === '1501');
            $total = collect($sheet)->first(fn ($r) => ($r[1] ?? null) === 'TOTAL');
            $this->assertNotNull($person);
            $this->assertNotNull($total);
            $this->assertEquals(30.0, (float) $person[8]);
            $this->assertEquals(30.0, (float) $total[8]);

            $series = $book->getSheetByName('Acumulado por mês')->toArray(null, false, false, false);
            $oct = collect($series)->first(fn ($r) => ($r[0] ?? null) === '2026-10');
            $nov = collect($series)->first(fn ($r) => ($r[0] ?? null) === '2026-11');
            $this->assertNotNull($oct);
            $this->assertNotNull($nov);
            $this->assertEquals(50.0, (float) $oct[4]);
            $this->assertEquals(30.0, (float) $nov[4]);
        } finally {
            @unlink($path);
        }
    }

    /** Insere $people pessoas com $months extratos por pagar cada (sem eventos de modelo, depressa). */
    private function bulk(int $people, int $months): void
    {
        $users = User::factory()->count($people)->create(['opening_retention_fund' => 50]);
        $rows = [];
        foreach ($users as $u) {
            for ($m = 1; $m <= $months; $m++) {
                $rows[] = [
                    'user_id' => $u->id, 'year' => 2026, 'month' => $m,
                    'commission_status_id' => $this->status[$m % 2 ? 'pending-receipt' : 'pending-payment'],
                    'total_api' => 0, 'gross_commission' => 10, 'retention_fund' => 1, 'net_amount' => 10,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            CancellationDebtBalance::create(['user_id' => $u->id, 'entry_type' => 'imported', 'amount' => -5, 'balance_after' => -5, 'description' => 'teste']);
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            Commission::insert($chunk);
        }
    }

    private function queriesFor(User $viewer): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->get(route('commissions.savings', ['mes' => '2026-10']))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    public function test_query_count_and_time_do_not_grow_with_people_and_months(): void
    {
        $ceo = $this->user('CEO');
        $this->bulk(2, 10);
        // O 1.º pedido aquece caches de definições (consultas que não se repetem).
        $this->queriesFor($ceo);
        $small = $this->queriesFor($ceo);

        $this->bulk(300, 10);
        $start = microtime(true);
        $large = $this->queriesFor($ceo);
        $elapsed = microtime(true) - $start;

        // Revisão do #947: antes, 300 pessoas × 10 meses levavam 6,35 s
        // (um where por pessoa sobre todas as linhas, 13 vezes).
        $this->assertSame($small, $large, 'o número de consultas não pode crescer com as pessoas');
        $this->assertLessThan(3.0, $elapsed, sprintf('a página levou %.2f s', $elapsed));
        fwrite(STDERR, sprintf("\n[LF-1651] 302 pessoas x 10 meses: %.2f s, %d consultas\n", $elapsed, $large));

        $this->actingAs($ceo)->get(route('commissions.savings', ['mes' => '2026-10']))
            ->assertInertia(fn (AssertableInertia $p) => $p
                ->where('totals.people', 302)
                ->where('totals.overdue_total', 302 * (100 + 5))
                ->where('totals.retention_fund', 302 * (50 + 10)));
    }
}
