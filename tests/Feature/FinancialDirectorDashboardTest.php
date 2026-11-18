<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\CommissionAdjustment;
use App\Models\CommissionPolicy;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\Funding;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyPayment;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\SalaryPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1376 — o painel da Diretora Financeira.
 *
 * Duas coisas são fixadas aqui:
 *
 * 1. **A flag.** Com `features.experimental` desligada o painel é o de hoje
 *    (Contratos · Total · Despesas · Pagamentos) e /painel/fecho não existe;
 *    com a flag ligada o fecho existe, é onde ela aterra, e os quatro
 *    separadores retirados redirecionam para lá — mas só para ela, nunca para
 *    o CEO.
 *
 * 2. **Os números.** Cada bloco planta sempre o vizinho que NÃO deve contar
 *    (o mês ao lado, a escritura já registada, o saldo já liquidado): uma
 *    amostra só com linhas contáveis não distingue um filtro de nenhum filtro.
 *    As definições estão em docs/dashboards/financeira.md.
 */
class FinancialDirectorDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $financeira;
    private User $ceo;
    private CommissionStatus $paid;
    private CommissionStatus $pendingPayment;
    private CommissionStatus $pendingReceipt;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('FinancialDirector', 'web');
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('Consultant', 'web');

        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        // contracts() lê $activeStatus->id / $refusedStatus->id sem guarda —
        // em produção existem sempre; numa base acabada de migrar não, e o
        // separador rebentava no teste em vez de na aplicação.
        PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);
        PolicyStatus::firstWhere('slug', 'cancelled')
            ?? PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);

        foreach ([
            [1, 'insurance-approved', 'Aprovada'],
            [1, 'insurance-refused', 'Recusada'],
            [1, 'insurance-pending-validation', 'Pendente de Validação'],
        ] as [$sector, $slug, $name]) {
            if (! \App\Models\ProposalStatus::where('slug', $slug)->exists()) {
                (new \App\Models\ProposalStatus())->forceFill([
                    'slug' => $slug,
                    'name' => $name,
                    'business_sector_id' => $sector,
                ])->save();
            }
        }

        $this->paid = CommissionStatus::firstWhere('slug', 'paid')
            ?? CommissionStatus::forceCreate(['name' => 'Paga', 'slug' => 'paid']);
        $this->pendingPayment = CommissionStatus::firstWhere('slug', 'pending-payment')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Pagamento', 'slug' => 'pending-payment']);
        $this->pendingReceipt = CommissionStatus::firstWhere('slug', 'pending-receipt')
            ?? CommissionStatus::forceCreate(['name' => 'Pendente de Recibo', 'slug' => 'pending-receipt']);

        $this->financeira = $this->userWithRole('FinancialDirector');
        $this->ceo = $this->userWithRole('CEO');

        // O estado de partida dos testes é a produção: proposta desligada.
        config()->set('features.experimental', false);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create(['can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    private function experimental(bool $on): void
    {
        config()->set('features.experimental', $on);
    }

    /** Uma comissão de um mês, com estado e valor líquido. */
    private function commission(int $year, int $month, ?CommissionStatus $status = null, float $net = 100.0): Commission
    {
        return Commission::create([
            'user_id' => $this->userWithRole('Consultant')->id,
            'year' => $year,
            'month' => $month,
            'commission_status_id' => $status?->id,
            'total_api' => 0,
            'gross_commission' => $net,
            'retention_fund' => 0,
            'net_amount' => $net,
        ]);
    }

    /** Uma linha de apólice dentro de uma comissão (é o que os gráficos somam). */
    private function commissionLine(Commission $commission, float $amount, string $type = 'P'): CommissionPolicy
    {
        static $n = 0;

        return CommissionPolicy::create([
            'commission_id' => $commission->id,
            'user_id' => $commission->user_id,
            'status' => 'A',
            'type' => $type,
            'policy_number' => 'CP/'.str_pad((string) ++$n, 5, '0', STR_PAD_LEFT),
            'start_date' => now()->setDate($commission->year, $commission->month, 1)->toDateString(),
            'nif' => '123456789',
            'insurance_type' => 'vida',
            'payment_splitting' => 'A',
            'total_api' => 0,
            'total_commission' => $amount,
            'charged_base_ammount' => 0,
            'base_api' => 0,
            'base_rate' => 0,
            'base_commission' => 0,
            'charged_complementary_ammount' => 0,
            'complementary_api' => 0,
            'complementary_rate' => 0,
            'complementary_commission' => 0,
        ]);
    }

    private function fecho(array $query = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->financeira)->get(route('dashboard.close', $query));
    }

    /** Dinheiro viaja como "100.0000", 100 ou 100.0 — compara-se ao cêntimo. */
    private function money(float $expected): \Closure
    {
        return fn ($actual) => abs((float) $actual - $expected) < 0.005;
    }

    // ------------------------------------------------------------------
    // A flag
    // ------------------------------------------------------------------

    public function test_close_tab_does_not_exist_with_the_flag_off(): void
    {
        $this->experimental(false);

        $this->actingAs($this->financeira)
            ->get(route('dashboard.close'))
            ->assertNotFound();
    }

    public function test_with_the_flag_off_she_lands_on_payments_and_keeps_the_old_tabs(): void
    {
        $this->experimental(false);

        $this->actingAs($this->financeira)
            ->get(route('dashboard'))
            ->assertRedirect(route('dashboard.payments'));

        foreach (['payments', 'expenses', 'total', 'contracts'] as $reference) {
            $this->actingAs($this->financeira)
                ->get(route('dashboard.'.$reference))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('reference', $reference)
                    ->where('role', 'FinancialDirector'));
        }
    }

    public function test_with_the_flag_on_the_four_retired_tabs_redirect_her_to_the_close(): void
    {
        $this->experimental(true);

        $this->actingAs($this->financeira)
            ->get(route('dashboard'))
            ->assertRedirect(route('dashboard.close'));

        foreach (['payments', 'expenses', 'total', 'contracts'] as $reference) {
            $this->actingAs($this->financeira)
                ->get(route('dashboard.'.$reference))
                ->assertRedirect(route('dashboard.close'));
        }
    }

    public function test_the_ceo_keeps_the_four_tabs_with_the_flag_on(): void
    {
        $this->experimental(true);

        foreach (['payments', 'expenses', 'total', 'contracts'] as $reference) {
            $this->actingAs($this->ceo)
                ->get(route('dashboard.'.$reference))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('reference', $reference)
                    ->where('role', 'CEO'));
        }
    }

    public function test_the_ceo_reaches_the_close_because_his_panel_can_draw_it(): void
    {
        // A rota aceita-o (os ecrãs que o separador atalha são todos
        // CEO|FinancialDirector) e o CEODashboard tem o ramo 'close'. Sem o
        // ramo, isto passava na mesma e o CEO via uma página em branco — por
        // isso o teste-irmão em tests/js verifica o botão no painel dele.
        $this->experimental(true);

        $this->actingAs($this->ceo)
            ->get(route('dashboard.close'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('reference', 'close')
                ->where('role', 'CEO')
                ->etc());
    }

    public function test_a_consultant_never_reaches_the_close_even_with_the_flag_on(): void
    {
        $this->experimental(true);

        // O Consultor não chega ao Fecho do mês. Após o merge de `main`, o 403
        // que o RoleMiddleware lança passa a renderizar a página de erro
        // genérica (bootstrap/app.php) em vez de redirecionar para a homepage —
        // mudança global do main. O que importa continua a ser que NÃO renderiza
        // o painel.
        $this->actingAs($this->userWithRole('Consultant'))
            ->get(route('dashboard.close'))
            ->assertForbidden();
    }

    public function test_the_financial_director_now_has_a_collections_tab(): void
    {
        // Cobranças não é proposta: não depende da flag, e é company-wide.
        $this->experimental(false);

        $this->actingAs($this->financeira)
            ->get(route('dashboard.charges'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('reference', 'charges'));
    }

    // ------------------------------------------------------------------
    // Fecho do mês — os números
    // ------------------------------------------------------------------

    public function test_the_close_opens_on_the_latest_month_that_has_commissions(): void
    {
        $this->experimental(true);

        $this->commission(2026, 5, $this->pendingPayment);
        $this->commission(2026, 7, $this->pendingPayment);

        $this->fecho()
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('reference', 'close')
                ->where('resultados.close.year', 2026)
                ->where('resultados.close.month', 7)
                ->etc());
    }

    public function test_the_close_falls_back_to_the_current_month_with_no_commissions_at_all(): void
    {
        $this->experimental(true);

        $this->fecho()->assertInertia(fn (Assert $page) => $page
            ->where('resultados.close.year', (int) now()->year)
            ->where('resultados.close.month', (int) now()->month)
            ->etc());
    }

    public function test_the_month_can_be_chosen_and_a_nonsense_month_falls_back(): void
    {
        $this->experimental(true);

        $this->commission(2026, 7, $this->pendingPayment);

        $this->fecho(['ano' => 2026, 'mes' => 5])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.close.month', 5)
                ->etc());

        // Mês 13 não existe: volta ao defeito em vez de devolver um ecrã vazio.
        $this->fecho(['ano' => 2026, 'mes' => 13])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.close.month', 7)
                ->etc());
    }

    public function test_deeded_processes_awaiting_registration_ignore_the_month(): void
    {
        $this->experimental(true);

        $registered = Proposal::factory()->credit()->stage('Escriturado')->create();
        Funding::create([
            'number' => 'F1',
            'deed_date' => '2026-07-10',
            'deed_amount' => 1000,
            'user_id' => $this->financeira->id,
            'proposal_id' => $registered->id,
        ]);

        // Duas por marcar, e um processo noutra etapa que nunca conta.
        Proposal::factory()->credit()->stage('Escriturado')->count(2)->create();
        Proposal::factory()->credit()->stage('Escrituras Agendada')->create();

        $this->fecho(['ano' => 2026, 'mes' => 1])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.close.queue.awaiting_registration', 2)
                ->etc());

        // Outro mês, mesma fila: não tem período.
        $this->fecho(['ano' => 2026, 'mes' => 7])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.close.queue.awaiting_registration', 2)
                ->etc());
    }

    public function test_commission_cards_split_the_month_by_receipt_and_by_payment(): void
    {
        $this->experimental(true);

        $paidOne = $this->commission(2026, 7, $this->paid, 100);
        $pendingOne = $this->commission(2026, 7, $this->pendingPayment, 250);
        // «Por pagar» tem de apanhar os dois estados não-pagos, não só um.
        // (O código também trata commission_status_id NULL, que a coluna não
        // permite hoje — a guarda fica, o teste não pode plantar esse caso.)
        $this->commission(2026, 7, $this->pendingReceipt, 50);

        // A paga tem recibo; as outras duas não.
        CommissionReceipt::create([
            'commission_id' => $paidOne->id,
            'user_id' => $paidOne->user_id,
            'file_name' => 'recibo.pdf',
            'path' => 'recibos/recibo.pdf',
            'bucket' => 'documents',
        ]);

        // Um acerto manual entra no «Total líquido», como na lista da Financeira.
        CommissionAdjustment::create([
            'commission_id' => $pendingOne->id,
            'description' => 'Acerto',
            'amount' => 25,
            'created_by' => $this->financeira->id,
        ]);

        // O vizinho que não pode contar: o mês seguinte.
        $this->commission(2026, 8, $this->pendingPayment, 999);

        $response = $this->fecho(['ano' => 2026, 'mes' => 7]);
        $response
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.close.commissions.generated', 3)
                ->where('resultados.close.commissions.paid', 1)
                ->where('resultados.close.commissions.unpaid', 2)
                ->where('resultados.close.commissions.without_receipt', 2)
                // 100 + 250 + 50 + 25 de acerto
                ->where('resultados.close.commissions.net_amount', $this->money(425))
                // só as duas por pagar, sem o acerto
                ->where('resultados.close.commissions.unpaid_amount', $this->money(300))
                ->etc());

        // Pagas + Por pagar = Geradas, sempre: lido da página, não de literais
        // (LF-100847: era `assertSame(3, 1 + 2)`, que nunca podia falhar).
        $close = $response->viewData('page')['props']['resultados']['close']['commissions'];
        $this->assertSame($close['generated'], $close['paid'] + $close['unpaid']);
    }

    public function test_deeds_of_the_month_go_by_deed_date(): void
    {
        $this->experimental(true);

        $this->commission(2026, 7, $this->pendingPayment);

        Funding::create(['number' => 'A', 'deed_date' => '2026-07-02', 'deed_amount' => 100000, 'user_id' => $this->financeira->id]);
        Funding::create(['number' => 'B', 'deed_date' => '2026-07-28', 'deed_amount' => 50000, 'user_id' => $this->financeira->id]);
        // Escritura do mês seguinte: não entra.
        Funding::create(['number' => 'C', 'deed_date' => '2026-08-01', 'deed_amount' => 900000, 'user_id' => $this->financeira->id]);

        $this->fecho(['ano' => 2026, 'mes' => 7])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.close.deeds.count', 2)
                ->where('resultados.close.deeds.amount', $this->money(150000))
                ->etc());
    }

    public function test_internal_salaries_follow_the_chosen_month(): void
    {
        $this->experimental(true);

        SalaryPayment::create(['user_id' => $this->financeira->id, 'year' => 2026, 'month' => 7, 'amount' => 1200, 'created_by' => $this->financeira->id]);
        SalaryPayment::create(['user_id' => $this->ceo->id, 'year' => 2026, 'month' => 7, 'amount' => 800, 'created_by' => $this->financeira->id]);
        SalaryPayment::create(['user_id' => $this->ceo->id, 'year' => 2026, 'month' => 8, 'amount' => 5000, 'created_by' => $this->financeira->id]);

        $this->fecho(['ano' => 2026, 'mes' => 7])
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.close.salaries.count', 2)
                ->where('resultados.close.salaries.amount', $this->money(2000))
                ->etc());
    }

    public function test_cancellation_debt_is_the_last_balance_of_each_person_not_the_sum(): void
    {
        $this->experimental(true);

        $indebted = $this->userWithRole('Consultant');
        $settled = $this->userWithRole('Consultant');

        // Livro com três lançamentos: vale o último, 60 — não 100+... .
        CancellationDebtBalance::create(['user_id' => $indebted->id, 'entry_type' => 'debt', 'amount' => 100, 'balance_after' => 100]);
        CancellationDebtBalance::create(['user_id' => $indebted->id, 'entry_type' => 'recovery', 'amount' => -40, 'balance_after' => 60]);

        // Já liquidada: saldo zero, não conta nem no valor nem nas pessoas.
        CancellationDebtBalance::create(['user_id' => $settled->id, 'entry_type' => 'debt', 'amount' => 500, 'balance_after' => 500]);
        CancellationDebtBalance::create(['user_id' => $settled->id, 'entry_type' => 'recovery', 'amount' => -500, 'balance_after' => 0]);

        $this->fecho()
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.close.debt.people', 1)
                ->where('resultados.close.debt.amount', $this->money(60))
                ->etc());
    }

    // ------------------------------------------------------------------
    // Correções nos separadores que ficam com a flag desligada
    // ------------------------------------------------------------------

    public function test_the_monthly_commission_chart_uses_the_commission_month_not_the_run_month(): void
    {
        $this->experimental(false);

        // O caso real: a geração de julho corre em agosto.
        $july = $this->commission(now()->year, 7, $this->pendingPayment);
        $july->forceFill(['created_at' => now()->setDate(now()->year, 8, 3)])->save();
        $this->commissionLine($july, 300);

        $this->actingAs($this->financeira)
            ->get(route('dashboard.contracts'))
            ->assertInertia(function (Assert $page) {
                $chart = $page->toArray()['props']['resultados']['dash']['gastosInternos'];
                // índice 6 = julho, índice 7 = agosto
                $this->assertEqualsWithDelta(300, (float) $chart[6], 0.005, 'julho tem de somar no mês da comissão');
                $this->assertEqualsWithDelta(0, (float) $chart[7], 0.005, 'agosto (o mês da geração) tem de ficar a zero');
            });
    }

    public function test_pending_cancellation_receipts_are_counted_by_due_date(): void
    {
        $this->experimental(false);

        $policy = $this->somePolicy();

        // Recibos em processo de anulação nunca têm data de pagamento.
        PolicyPayment::create([
            'policy_id' => $policy->id,
            'receipt_number' => 'R1',
            'premium_total' => 50,
            'due_date' => now()->startOfMonth()->addDays(2),
            'payment_date' => null,
            'payment_status' => 'pending_cancellation',
        ]);
        // Vencimento no mês passado: não conta no mês corrente.
        PolicyPayment::create([
            'policy_id' => $policy->id,
            'receipt_number' => 'R2',
            'premium_total' => 50,
            'due_date' => now()->subMonthNoOverflow()->startOfMonth()->addDays(2),
            'payment_date' => null,
            'payment_status' => 'pending_cancellation',
        ]);

        $this->actingAs($this->financeira)
            ->get(route('dashboard.payments'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.payments.grupoInterno.pendentes', 1)
                ->etc());
    }

    public function test_the_last_month_card_compares_with_the_month_before_it(): void
    {
        $this->experimental(false);

        $lastMonth = now()->subMonthNoOverflow();
        $before = now()->subMonthsNoOverflow(2);

        $a = $this->commission((int) $lastMonth->year, (int) $lastMonth->month, $this->pendingPayment);
        $this->commissionLine($a, 150);

        $b = $this->commission((int) $before->year, (int) $before->month, $this->pendingPayment);
        $this->commissionLine($b, 100);

        $this->actingAs($this->financeira)
            ->get(route('dashboard.payments'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('resultados.payments.ultimoMes', $this->money(150))
                // 150 contra 100 = +50 %, e NÃO o mês corrente contra o passado
                // (que é -100 %, o valor que este cartão mostrava antes).
                ->where('resultados.payments.variacaoUltimoMes', $this->money(50))
                ->where('resultados.payments.variacaoGastos', $this->money(-100))
                ->etc());
    }

    private function somePolicy(): Policy
    {
        $type = InsuranceType::forceCreate([
            'business_sector_id' => 1,
            'name' => 'Vida Teste',
            'slug' => 'vida-teste-'.uniqid(),
            'rv_code' => 'VT',
        ]);
        $active = PolicyStatus::firstWhere('slug', 'active');

        return Policy::create([
            'number' => '07/000001',
            'start_date' => now()->startOfMonth(),
            'is_reactivated' => false,
            'base_api' => 100,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $type->id,
            'policy_status_id' => $active->id,
            'user_id' => $this->financeira->id,
        ]);
    }
}
