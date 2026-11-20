<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Models\UserPayFlagChange;
use App\Services\Commissions\CommissionGenerator;
use App\Support\PayFlags;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1393 — «recebe comissões» e «recebe salário» por pessoa, com histórico.
 *
 * O interruptor vale ao mês (effective_from = dia 1). A geração de comissões
 * (página, por pessoa, comando, e o próprio gerador) salta quem o tem desligado
 * no mês gerado; os Pagamentos internos só listam e só lançam salário a quem
 * tem «recebe salário» ligado. Só o CEO e a Direção Financeira mudam, nunca o
 * seu próprio, e cada mudança fica no histórico com quem e quando.
 */
class PayFlagsTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $fd;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 11, 15, 10));

        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }
        foreach (['pending-receipt' => 'Pendente de Recibo', 'pending-payment' => 'Pendente de Pagamento', 'paid' => 'Pago'] as $slug => $name) {
            CommissionStatus::firstWhere('slug', $slug) ?? CommissionStatus::forceCreate(['name' => $name, 'slug' => $slug]);
        }

        $this->ceo = $this->person('CEO');
        $this->fd = $this->person('FinancialDirector');
        $this->agent = $this->person('Consultant');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $role, array $attrs = []): User
    {
        $user = User::factory()->create($attrs);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function putFlag(User $actor, User|int $target, array $payload)
    {
        $id = $target instanceof User ? $target->id : $target;

        return $this->actingAs($actor)->put(route('staff.pay-flags.update', $id), $payload);
    }

    private function staleCommission(User $user, int $year, int $month): Commission
    {
        return Commission::create([
            'year' => $year, 'month' => $month, 'user_id' => $user->id,
            'commission_status_id' => CommissionStatus::firstWhere('slug', 'pending-receipt')->id,
            'total_api' => 1000, 'gross_commission' => 321.87, 'retention_fund' => 0,
            'net_amount' => 321.87, 'commission_refund_total' => 0, 'total_charged' => 0,
            'cancellation_debt_created' => 0, 'cancellation_debt_deducted' => 0,
        ]);
    }

    // ---- defaults ----------------------------------------------------------

    public function test_defaults_keep_todays_behaviour(): void
    {
        $this->assertTrue(PayFlags::receivesCommissions($this->agent, 2026, 11));
        $this->assertFalse(PayFlags::receivesSalary($this->agent, 2026, 11));
        $this->assertDatabaseCount('user_pay_flag_changes', 0);
    }

    public function test_a_just_created_model_without_the_db_defaults_still_receives_commissions(): void
    {
        // User::factory()->create() não traz os defaults da base para o modelo.
        $user = User::factory()->create();
        $this->assertNull($user->getAttributes()['receives_commissions'] ?? null);
        $this->assertTrue(PayFlags::receivesCommissions($user, 2026, 11));
        $this->assertFalse(PayFlags::receivesSalary($user, 2026, 11));
    }

    public function test_the_migration_backfills_receives_salary_from_is_interno(): void
    {
        $interno = $this->person('AdministrativeCoordinator', ['is_interno' => true]);
        $other = $this->person('Consultant', ['is_interno' => false]);
        // Como estava antes da migração: a coluna nova no default.
        User::whereKey([$interno->id, $other->id])->update(['receives_salary' => false]);

        $migration = require database_path('migrations/2026_11_01_100000_add_pay_flags_to_users.php');
        $migration->up();

        $this->assertTrue($interno->fresh()->receives_salary);
        $this->assertFalse($other->fresh()->receives_salary);
        $this->assertTrue($interno->fresh()->receives_commissions);
    }

    // ---- valor ao mês -------------------------------------------------------

    public function test_value_is_per_month_with_history(): void
    {
        PayFlags::set($this->agent, PayFlags::COMMISSIONS, false, Carbon::create(2026, 12, 20), $this->ceo);

        $this->assertTrue(PayFlags::receivesCommissions($this->agent->fresh(), 2026, 11), 'antes da mudança vale o old_value');
        $this->assertFalse(PayFlags::receivesCommissions($this->agent->fresh(), 2026, 12));
        $this->assertFalse(PayFlags::receivesCommissions($this->agent->fresh(), 2027, 1));

        PayFlags::set($this->agent->fresh(), PayFlags::COMMISSIONS, true, Carbon::create(2027, 2, 1), $this->ceo);
        $this->assertFalse(PayFlags::receivesCommissions($this->agent->fresh(), 2027, 1));
        $this->assertTrue(PayFlags::receivesCommissions($this->agent->fresh(), 2027, 2));
        $this->assertTrue(PayFlags::receivesCommissions($this->agent->fresh(), 2026, 11));

        $first = UserPayFlagChange::orderBy('id')->first();
        $this->assertSame('2026-12-01', $first->effective_from->toDateString(), 'normalizado ao dia 1');
        // A coluna ficou com o último valor gravado, mas com histórico não é ela que decide.
        $this->assertTrue($this->agent->fresh()->receives_commissions);
    }

    // ---- geração de comissões ----------------------------------------------

    public function test_generator_skips_a_person_with_commissions_off_and_runs_for_one_with_them_on(): void
    {
        $other = $this->person('Consultant');
        $offRow = $this->staleCommission($this->agent, 2026, 10);
        $onRow = $this->staleCommission($other, 2026, 10);
        PayFlags::set($this->agent, PayFlags::COMMISSIONS, false, Carbon::create(2026, 10, 1), $this->ceo);

        $generator = app(CommissionGenerator::class);
        $generator->generateCommission($this->agent->fresh(), 10, 2026);
        $generator->generateCommission($other->fresh(), 10, 2026);

        // Sem apólices, uma geração que corre apaga a linha antiga e não cria outra.
        // Desligado: nada corre, a linha já gravada fica.
        $this->assertDatabaseHas('commissions', ['id' => $offRow->id]);
        $this->assertDatabaseMissing('commissions', ['id' => $onRow->id]);
    }

    public function test_single_user_generation_with_commissions_off_says_so_and_keeps_a_payable_row(): void
    {
        PayFlags::set($this->agent, PayFlags::COMMISSIONS, false, Carbon::create(2026, 10, 1), $this->ceo);
        $row = $this->staleCommission($this->agent, 2026, 10);

        // Revisão #822, MED-1: gera (a dívida de cancelados conta), sem pagamento.
        $this->actingAs($this->fd)
            ->postJson(route('generate-commission'), ['month' => 10, 'year' => 2026, 'user_id' => $this->agent->id])
            ->assertOk()
            ->assertJsonPath('payout_off', true);

        // Pergunta 1 do cartão (MED-2): uma linha a pagar já gravada fica.
        $this->assertDatabaseHas('commissions', ['id' => $row->id, 'net_amount' => 321.87]);

        // O mês anterior à mudança ainda gera.
        $this->staleCommission($this->agent, 2026, 9);
        $this->actingAs($this->fd)
            ->postJson(route('generate-commission'), ['month' => 9, 'year' => 2026, 'user_id' => $this->agent->id])
            ->assertOk();
    }

    // ---- pagamentos internos -----------------------------------------------

    public function test_salary_cannot_be_registered_for_someone_without_salary(): void
    {
        $this->actingAs($this->fd)
            ->postJson('/api/salaries', ['user_id' => $this->agent->id, 'month' => 11, 'year' => 2026, 'amount' => 900])
            ->assertStatus(422);
        $this->assertDatabaseCount('salary_payments', 0);

        PayFlags::set($this->agent, PayFlags::SALARY, true, Carbon::create(2026, 11, 1), $this->ceo);
        $this->actingAs($this->fd)
            ->postJson('/api/salaries', ['user_id' => $this->agent->id, 'month' => 11, 'year' => 2026, 'amount' => 900])
            ->assertCreated();
        // Outubro, antes de ligar: continua recusado.
        $this->actingAs($this->fd)
            ->postJson('/api/salaries', ['user_id' => $this->agent->id, 'month' => 10, 'year' => 2026, 'amount' => 900])
            ->assertStatus(422);
        $this->assertSame(1, SalaryPayment::count());
    }

    public function test_internal_payments_list_follows_receives_salary(): void
    {
        $paid = $this->person('AdministrativeCoordinator', ['is_interno' => true, 'receives_salary' => true]);
        // is_interno sem salário: já não aparece.
        $internoNoSalary = $this->person('AdministrativeCoordinator', ['is_interno' => true, 'receives_salary' => false]);
        // Desligado a partir deste mês: aparece para fechar o mês anterior.
        $stoppedNow = $this->person('AdministrativeCoordinator', ['receives_salary' => true]);
        PayFlags::set($stoppedNow, PayFlags::SALARY, false, Carbon::create(2026, 11, 1), $this->ceo);
        // Desligado desde o mês passado: já não aparece.
        $stoppedBefore = $this->person('AdministrativeCoordinator', ['receives_salary' => true]);
        PayFlags::set($stoppedBefore, PayFlags::SALARY, false, Carbon::create(2026, 10, 1), $this->ceo);
        // Ligado só a partir do mês que vem: ainda não aparece.
        $future = $this->person('AdministrativeCoordinator');
        PayFlags::set($future, PayFlags::SALARY, true, Carbon::create(2026, 12, 1), $this->ceo);

        $this->actingAs($this->fd)->get(route('payments.internal'))
            ->assertInertia(function (Assert $page) use ($paid, $stoppedNow) {
                $ids = collect($page->toArray()['props']['internos'])->pluck('id')->sort()->values()->all();
                $this->assertSame(collect([$paid->id, $stoppedNow->id])->sort()->values()->all(), $ids);
            });
    }

    // ---- quem muda ---------------------------------------------------------

    public function test_ceo_and_financial_director_change_a_flag_and_the_history_says_who_and_when(): void
    {
        $this->putFlag($this->fd, $this->agent, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2026-12'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->putFlag($this->ceo, $this->agent, ['flag' => 'receives_salary', 'value' => true, 'from' => '2026-11'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $rows = UserPayFlagChange::where('user_id', $this->agent->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['receives_commissions', false, true, '2026-12-01', $this->fd->id],
            [$rows[0]->flag, $rows[0]->new_value, $rows[0]->old_value, $rows[0]->effective_from->toDateString(), $rows[0]->changed_by_user_id]);
        $this->assertSame(['receives_salary', true, false, '2026-11-01', $this->ceo->id],
            [$rows[1]->flag, $rows[1]->new_value, $rows[1]->old_value, $rows[1]->effective_from->toDateString(), $rows[1]->changed_by_user_id]);
        $this->assertNotNull($rows[0]->created_at);
    }

    /** @return array<string, array{0: string}> */
    public static function nonEditorRoles(): array
    {
        return [
            'Diretor de Operações' => ['OperationsDirector'],
            'Coordenação Nacional' => ['NationalCoordinator'],
            'Coordenação Administrativa' => ['AdministrativeCoordinator'],
            'Diretor de Equipa' => ['TeamDirector'],
            'SuperAdmin' => ['SuperAdmin'],
            'Consultor' => ['Consultant'],
            'Gestora de Crédito' => ['CreditTeamManager'],
        ];
    }

    /** @dataProvider nonEditorRoles */
    public function test_other_roles_cannot_change_flags(string $role): void
    {
        $actor = $this->person($role);
        $response = $this->putFlag($actor, $this->agent, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2026-12']);
        // Quem não chega a /equipa é mandado embora pelo staff.access (302);
        // quem chega e não é CEO/DF leva 403 do controlador. Nunca grava.
        $expected = in_array($role, ['SuperAdmin', 'Consultant', 'CreditTeamManager'], true) ? 302 : 403;
        $response->assertStatus($expected);
        $this->assertDatabaseCount('user_pay_flag_changes', 0);
        $this->assertTrue($this->agent->fresh()->receives_commissions);
    }

    public function test_a_non_editor_learns_nothing_about_ids_and_an_editor_gets_404_for_a_missing_one(): void
    {
        $actor = $this->person('OperationsDirector');
        $this->putFlag($actor, 999999, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2026-12'])
            ->assertForbidden();
        $this->putFlag($this->ceo, 999999, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2026-12'])
            ->assertNotFound();
    }

    public function test_nobody_changes_their_own_flags(): void
    {
        $this->putFlag($this->fd, $this->fd, ['flag' => 'receives_salary', 'value' => true, 'from' => '2026-12'])
            ->assertForbidden();
        $this->putFlag($this->ceo, $this->ceo, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2026-12'])
            ->assertForbidden();
        $this->assertDatabaseCount('user_pay_flag_changes', 0);
    }

    public function test_refusals_write_nothing(): void
    {
        // Mais antigo do que o mês passado.
        $this->putFlag($this->ceo, $this->agent, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2026-09'])
            ->assertSessionHasErrors('from');
        // Formato e interruptor desconhecido.
        $this->putFlag($this->ceo, $this->agent, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2026-12-01'])
            ->assertSessionHasErrors('from');
        $this->putFlag($this->ceo, $this->agent, ['flag' => 'is_interno', 'value' => false, 'from' => '2026-12'])
            ->assertSessionHasErrors('flag');
        // Já é esse o valor.
        $this->putFlag($this->ceo, $this->agent, ['flag' => 'receives_commissions', 'value' => true, 'from' => '2026-12'])
            ->assertSessionHasErrors('value');
        // Comissões de um mês já pago (outubro).
        $paid = $this->staleCommission($this->person('Consultant'), 2026, 10);
        $paid->update(['commission_status_id' => CommissionStatus::firstWhere('slug', 'paid')->id]);
        $this->putFlag($this->ceo, $this->agent, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2026-10'])
            ->assertSessionHasErrors('from');
        // …mas a partir de novembro pode.
        $this->putFlag($this->ceo, $this->agent, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2026-11'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('user_pay_flag_changes', 1);
    }

    /**
     * LF-100964 (auditoria ronda 9): a guarda vê TODOS os meses desde «a
     * partir de» até hoje, não só o primeiro. Outubro está aberto mas
     * novembro (o mês corrente) já está pago: ligar a partir de outubro
     * mudava também novembro, que já foi pago.
     */
    public function test_a_paid_month_after_from_also_refuses(): void
    {
        $paid = $this->staleCommission($this->person('Consultant'), 2026, 11);
        $paid->update(['commission_status_id' => CommissionStatus::firstWhere('slug', 'paid')->id]);

        $this->putFlag($this->ceo, $this->agent, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2026-10'])
            ->assertSessionHasErrors(['from' => 'As comissões de 11/2026 já foram pagas: escolha um mês seguinte.']);

        $this->assertDatabaseCount('user_pay_flag_changes', 0);
    }

    // ---- ficha -------------------------------------------------------------

    public function test_the_staff_page_shows_flags_and_who_may_edit(): void
    {
        PayFlags::set($this->agent, PayFlags::COMMISSIONS, false, Carbon::create(2026, 12, 1), $this->ceo);

        $this->actingAs($this->fd)->get(route('staff.edit', $this->agent->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('payFlags.can_edit', true)
                ->where('payFlags.flags.receives_commissions.current', true)
                ->where('payFlags.flags.receives_commissions.scheduled.value', false)
                ->where('payFlags.flags.receives_commissions.scheduled.from', '2026-12')
                ->where('payFlags.history.0.changed_by', $this->ceo->name)
                ->where('payFlags.min_from', '2026-10'));

        $this->actingAs($this->person('OperationsDirector'))->get(route('staff.edit', $this->agent->id))
            ->assertInertia(fn (Assert $page) => $page->where('payFlags.can_edit', false));

        // DE limitado à equipa: sem a parte salarial no payload.
        $de = $this->person('TeamDirector');
        $this->agent->forceFill(['supervisor_id' => $de->id])->save();
        $this->actingAs($de)->get(route('staff.edit', $this->agent->id))
            ->assertInertia(function (Assert $page) {
                $page->where('payFlags', null);
                // Revisão #822, LOW-1: nem pelo modelo inteiro em `user`.
                $user = $page->toArray()['props']['user'];
                $this->assertArrayNotHasKey('receives_salary', $user);
                $this->assertArrayNotHasKey('receives_commissions', $user);
                $this->assertArrayHasKey('name', $user);
            });

        // Âncora: quem vê a parte salarial continua a receber o campo.
        $this->actingAs($this->fd)->get(route('staff.edit', $this->agent->id))
            ->assertInertia(fn (Assert $page) => $page->has('user.receives_salary'));
    }

    // ---- revisão #822: agendadas -------------------------------------------

    public function test_a_scheduled_change_does_not_move_the_column_or_the_menu_early(): void
    {
        $interno = $this->person('AdministrativeCoordinator', ['is_interno' => true, 'receives_salary' => true]);
        PayFlags::set($interno, PayFlags::SALARY, false, Carbon::create(2026, 12, 1), $this->ceo);

        $this->assertTrue($interno->fresh()->receives_salary, 'agendada para dezembro: a coluna não muda em novembro');
        $this->assertTrue(PayFlags::receivesSalary($interno->fresh(), 2026, 11));
        $this->assertFalse(PayFlags::receivesSalary($interno->fresh(), 2026, 12));

        // O menu («Os meus recibos») lê o valor do mês pelo histórico.
        $other = $this->person('AdministrativeCoordinator', ['receives_salary' => false]);
        PayFlags::set($other, PayFlags::SALARY, true, Carbon::create(2026, 11, 1), $this->ceo);
        $this->assertTrue($other->fresh()->receives_salary, 'a que já vale escreve a coluna');

        Carbon::setTestNow(Carbon::create(2026, 12, 2, 10));
        $this->actingAs($interno->fresh())->get(route('payments.my-receipts'))
            ->assertInertia(fn (Assert $page) => $page->where('auth.user.receives_salary', false));
    }

    public function test_a_newer_change_supersedes_a_later_scheduled_one(): void
    {
        // Desligado a partir de janeiro (agendado)…
        $this->putFlag($this->ceo, $this->agent, ['flag' => 'receives_commissions', 'value' => false, 'from' => '2027-01'])
            ->assertSessionHasNoErrors();
        // …e depois «ligado a partir de dezembro»: já está ligado em dezembro,
        // mas sobrepõe-se ao agendado e tem de ser aceite.
        $this->putFlag($this->ceo, $this->agent, ['flag' => 'receives_commissions', 'value' => true, 'from' => '2026-12'])
            ->assertSessionHasNoErrors();

        $agent = $this->agent->fresh();
        $this->assertTrue(PayFlags::receivesCommissions($agent, 2026, 12));
        $this->assertTrue(PayFlags::receivesCommissions($agent, 2027, 1), 'a mais recente vale de dezembro para a frente');
        $this->assertTrue(PayFlags::receivesCommissions($agent, 2027, 6));

        $this->actingAs($this->fd)->get(route('staff.edit', $this->agent->id))
            ->assertInertia(fn (Assert $page) => $page->where('payFlags.flags.receives_commissions.scheduled', null));

        // Sem nada agendado depois, repetir o valor continua recusado.
        $this->putFlag($this->ceo, $this->agent, ['flag' => 'receives_commissions', 'value' => true, 'from' => '2026-12'])
            ->assertSessionHasErrors('value');
    }
}
