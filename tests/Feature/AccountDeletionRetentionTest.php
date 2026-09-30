<?php

namespace Tests\Feature;

use App\Exceptions\AccountHasRetainedRecordsException;
use App\Models\Commission;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Models\Proposal;
use App\Models\SalaryPayment;
use App\Models\User;
use App\Support\AccountDeletionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * LF-100432 — «Eliminar Conta» (DELETE /perfil) fazia hard-delete do
 * utilizador, e as FKs em cascata a partir de `users` levavam as comissões
 * PAGAS, os recibos, os pagamentos e os processos dos clientes.
 *
 * Cada recusa tem ao lado a âncora positiva: uma conta sem registos continua
 * a apagar-se pela mesma rota (o bloqueio não é «a rota deixou de funcionar»).
 */
class AccountDeletionRetentionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * FKs em cascata para `users` em tabelas com nome financeiro/processo que
     * ficam DE FORA da guarda, com a razão. Tudo o resto tem de estar em
     * AccountDeletionGuard::RETAINED.
     */
    private const NOT_RETAINED = [
        'commission_settings.user_id' => 'regras de comissão próprias do utilizador: configuração, não registo de pagamento',
        'policy_risk_alerts.user_id' => 'avisos de risco mostrados ao utilizador (pop-up), não registo financeiro',
    ];

    private function commission(User $user, string $slug): Commission
    {
        $status = CommissionStatus::firstWhere('slug', $slug)
            ?? CommissionStatus::forceCreate(['name' => ucfirst($slug), 'slug' => $slug]);

        return Commission::create([
            'year' => 2026,
            'month' => 5,
            'user_id' => $user->id,
            'commission_status_id' => $status->id,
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

    private function deleteOwnAccount(User $user)
    {
        return $this->actingAs($user)->from('/perfil')->delete('/perfil', ['password' => 'password']);
    }

    public function test_a_paid_commission_and_its_receipt_block_self_delete_and_survive(): void
    {
        // Âncora: a mesma rota apaga uma conta sem registos.
        $clean = User::factory()->create();
        $this->deleteOwnAccount($clean)->assertSessionHasNoErrors()->assertRedirect('/');
        $this->assertNull($clean->fresh());
        $this->assertGuest();

        $agent = User::factory()->create();
        $paid = $this->commission($agent, 'paid');
        $receipt = $this->receipt($paid);

        $this->deleteOwnAccount($agent)
            ->assertRedirect('/perfil')
            ->assertSessionHasErrors(['account' => AccountHasRetainedRecordsException::MESSAGE]);

        $this->assertNotNull($agent->fresh(), 'A conta foi apagada.');
        $this->assertAuthenticatedAs($agent);
        $this->assertNotNull(Commission::find($paid->id), 'A comissão paga foi apagada.');
        $this->assertNotNull(CommissionReceipt::find($receipt->id), 'O recibo foi apagado.');
    }

    public function test_a_wrong_password_still_answers_with_the_password_error_first(): void
    {
        $agent = User::factory()->create();
        $this->commission($agent, 'paid');

        $this->actingAs($agent)->from('/perfil')->delete('/perfil', ['password' => 'errada'])
            ->assertSessionHasErrors('password')
            ->assertSessionDoesntHaveErrors('account');
    }

    /**
     * A cascata não se fica pelos registos DO utilizador: `salary_payments.
     * created_by` também é ON DELETE CASCADE — quem registou o salário de
     * outra pessoa apagava-o ao apagar a própria conta.
     */
    public function test_registering_someone_elses_salary_payment_blocks_self_delete(): void
    {
        $admin = User::factory()->create();
        $interno = User::factory()->create();
        $salary = SalaryPayment::create([
            'user_id' => $interno->id,
            'month' => 5,
            'year' => 2026,
            'amount' => 1234.5,
            'is_paid' => true,
            'paid_at' => now(),
            'created_by' => $admin->id,
        ]);

        $this->assertSame(['pagamentos'], AccountDeletionGuard::retainedRecords($admin));

        $this->deleteOwnAccount($admin)->assertSessionHasErrors('account');

        $this->assertNotNull($admin->fresh());
        $this->assertNotNull(SalaryPayment::find($salary->id), 'O salário de outra pessoa foi apagado.');
    }

    public function test_a_created_client_process_blocks_self_delete(): void
    {
        $consultant = User::factory()->create();
        $proposal = Proposal::factory()->create(['creator_id' => $consultant->id]);

        $this->deleteOwnAccount($consultant)->assertSessionHasErrors('account');

        $this->assertNotNull(Proposal::find($proposal->id), 'O processo do cliente foi apagado.');
    }

    /** Nenhum caminho futuro (admin, comando) apaga a conta pelo modelo. */
    public function test_deleting_the_model_directly_is_refused_too(): void
    {
        $clean = User::factory()->create();
        $this->assertTrue($clean->delete());

        $agent = User::factory()->create();
        $paid = $this->commission($agent, 'paid');

        try {
            $agent->delete();
            $this->fail('User::delete() apagou uma conta com comissões.');
        } catch (AccountHasRetainedRecordsException $e) {
            $this->assertSame(['comissões'], $e->records);
        }

        $this->assertNotNull($agent->fresh());
        $this->assertNotNull(Commission::find($paid->id));
    }

    public function test_the_profile_page_shows_the_reason_instead_of_the_button(): void
    {
        $clean = User::factory()->create();
        $props = $this->actingAs($clean)->get('/perfil')->assertOk()->viewData('page')['props'];
        $this->assertArrayHasKey('accountDeletionBlocked', $props);
        $this->assertNull($props['accountDeletionBlocked']);

        $agent = User::factory()->create();
        $this->commission($agent, 'pending-receipt');
        $props = $this->actingAs($agent)->get('/perfil')->assertOk()->viewData('page')['props'];
        $this->assertSame(AccountHasRetainedRecordsException::MESSAGE, $props['accountDeletionBlocked']);
    }

    /**
     * A lista da guarda vem da BD que os testes migram: cada entrada tem de ser
     * mesmo uma FK em cascata para `users` (uma coluna com o nome errado, ou uma
     * FK que deixou de ser cascata, fica à vista), e cada FK em cascata para
     * `users` numa tabela de comissões/pagamentos/recibos/processos tem de
     * estar na lista ou em NOT_RETAINED com a razão — uma tabela nova desse
     * género faz este teste falhar até alguém decidir.
     */
    public function test_the_retained_list_matches_the_cascading_foreign_keys(): void
    {
        $cascades = collect(DB::select(
            "SELECT k.TABLE_NAME AS t, k.COLUMN_NAME AS c
               FROM information_schema.KEY_COLUMN_USAGE k
               JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                 ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
                AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
                AND r.TABLE_NAME = k.TABLE_NAME
              WHERE k.CONSTRAINT_SCHEMA = DATABASE()
                AND k.REFERENCED_TABLE_NAME = 'users'
                AND r.DELETE_RULE = 'CASCADE'"
        ))->map(fn ($row) => "{$row->t}.{$row->c}");

        // Âncora: a FK que deu origem ao cartão está lá.
        $this->assertContains('commissions.user_id', $cascades->all());

        $retained = collect(AccountDeletionGuard::RETAINED)->map(fn ($e) => "{$e[0]}.{$e[1]}");
        foreach ($retained as $entry) {
            $this->assertContains($entry, $cascades->all(), "{$entry} não é uma FK em cascata para users.");
        }

        $financial = $cascades
            ->filter(fn ($fk) => preg_match('/^(commission|salary|retention|receipt|payment|proposal|polic)/', $fk))
            ->reject(fn ($fk) => array_key_exists($fk, self::NOT_RETAINED))
            ->values();
        $this->assertSame([], $financial->diff($retained)->values()->all(), 'FK em cascata para users sem decisão na guarda.');
    }
}
