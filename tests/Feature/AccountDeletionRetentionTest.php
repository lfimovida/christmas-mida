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
        $agent = User::factory()->create();
        $paid = $this->commission($agent, 'paid');
        $receipt = $this->receipt($paid);

        // Âncora, com as tabelas JÁ preenchidas por outra pessoa (uma guarda
        // que ignorasse o dono bloqueava toda a gente): quem só marcou o
        // recibo como pago (`paid_by`, SET NULL) apaga-se pela mesma rota.
        $clean = User::factory()->create();
        $receipt->forceFill(['paid_by' => $clean->id])->save();
        $this->deleteOwnAccount($clean)->assertSessionHasNoErrors()->assertRedirect('/');
        $this->assertNull($clean->fresh());
        $this->assertGuest();
        $this->assertNull($receipt->fresh()->paid_by);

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
        $agent = User::factory()->create();
        $paid = $this->commission($agent, 'paid');

        // Âncora com a tabela já preenchida por outra pessoa.
        $clean = User::factory()->create();
        $this->assertTrue($clean->delete());

        try {
            $agent->delete();
            $this->fail('User::delete() apagou uma conta com comissões.');
        } catch (AccountHasRetainedRecordsException $e) {
            $this->assertSame(['comissões'], $e->records);
        }

        $this->assertNotNull($agent->fresh());
        $this->assertNotNull(Commission::find($paid->id));
    }

    /**
     * Revisão (A/B): uma dívida de estornos importada existe SEM comissão
     * nenhuma — a conta passava a guarda e a dívida ia em cascata.
     */
    public function test_an_imported_cancellation_debt_alone_blocks_self_delete_and_survives(): void
    {
        $agent = User::factory()->create();
        $debtId = DB::table('cancellation_debt_balances')->insertGetId([
            'user_id' => $agent->id,
            'entry_type' => 'imported',
            'amount' => 850,
            'balance_after' => 850,
            'description' => 'Saldo inicial importado',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame(['dívidas de estornos'], AccountDeletionGuard::retainedRecords($agent));
        $this->deleteOwnAccount($agent)->assertSessionHasErrors('account');

        $this->assertNotNull($agent->fresh());
        $this->assertTrue(DB::table('cancellation_debt_balances')->where('id', $debtId)->exists(), 'A dívida foi apagada.');
    }

    /**
     * `commission_adjustments.created_by` é RESTRICT: sem a guarda, o DELETE
     * falhava com 500 DEPOIS do logout (conta intacta, pessoa fora da sessão).
     */
    public function test_an_adjustment_author_is_refused_before_logout_not_with_a_500(): void
    {
        $director = User::factory()->create();
        $agent = User::factory()->create();
        $commission = $this->commission($agent, 'pending-receipt');
        DB::table('commission_adjustments')->insert([
            'commission_id' => $commission->id,
            'description' => 'Correcção',
            'amount' => 12.34,
            'category' => 'correction',
            'created_by' => $director->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->deleteOwnAccount($director)
            ->assertRedirect('/perfil')
            ->assertSessionHasErrors(['account' => AccountHasRetainedRecordsException::MESSAGE]);
        $this->assertAuthenticatedAs($director);
    }

    public function test_the_profile_page_shows_the_reason_instead_of_the_button(): void
    {
        $agent = User::factory()->create();
        $this->commission($agent, 'pending-receipt');

        // Âncora com a tabela já preenchida por outra pessoa.
        $clean = User::factory()->create();
        $props = $this->actingAs($clean)->get('/perfil')->assertOk()->viewData('page')['props'];
        $this->assertArrayHasKey('accountDeletionBlocked', $props);
        $this->assertNull($props['accountDeletionBlocked']);

        $props = $this->actingAs($agent)->get('/perfil')->assertOk()->viewData('page')['props'];
        $this->assertSame(AccountHasRetainedRecordsException::MESSAGE, $props['accountDeletionBlocked']);
    }

    /**
     * Filhos em cascata (a qualquer profundidade) das tabelas em NOT_RETAINED
     * que podem ir com a conta, com a razão. Revisão C: `academy_trainers`
     * parecia «a ficha da própria pessoa» e levava as tentativas e presenças
     * dos formandos por quizzes/horários; a primeira rede só olhava um nível.
     */
    private const NOT_RETAINED_CASCADE_CHILDREN = [
        'mida_messages' => 'mensagens das conversas da própria pessoa com a Mida',
        'academy_video_questions' => 'respostas às perguntas da própria pessoa num vídeo (auto-referência)',
        'post_training_form_answers' => 'respostas da própria pessoa ao pós-formação',
        'post_training_notes' => 'notas sobre as respostas da própria pessoa',
    ];

    /** @return \Illuminate\Support\Collection<int, object{t: string, c: string, p: string, rule: string}> */
    private function foreignKeys()
    {
        // Filtrar pelas três colunas de schema: sem isso o information_schema
        // materializa as ~100 BDs do servidor de testes (51 s contra 0,07 s).
        return collect(DB::select(
            "SELECT k.TABLE_NAME AS t, k.COLUMN_NAME AS c, k.REFERENCED_TABLE_NAME AS p, r.DELETE_RULE AS rule
               FROM information_schema.KEY_COLUMN_USAGE k
               JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                 ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
                AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
                AND r.TABLE_NAME = k.TABLE_NAME
              WHERE k.CONSTRAINT_SCHEMA = DATABASE()
                AND k.TABLE_SCHEMA = DATABASE()
                AND r.CONSTRAINT_SCHEMA = DATABASE()
                AND k.REFERENCED_TABLE_NAME IS NOT NULL"
        ));
    }

    /**
     * A lista vem da BD que os testes migram. TODAS as FKs para `users` que
     * não são SET NULL (cascata, RESTRICT, NO ACTION) têm de estar em
     * AccountDeletionGuard::RETAINED ou em ::NOT_RETAINED com a razão: uma FK
     * nova, com qualquer nome, fica vermelha até alguém decidir. E cada
     * entrada das duas listas tem de ser mesmo uma dessas FKs (coluna com o
     * nome errado, ou FK que deixou de existir, fica à vista).
     */
    public function test_every_foreign_key_to_users_is_classified(): void
    {
        $fks = $this->foreignKeys()
            ->filter(fn ($fk) => $fk->p === 'users' && $fk->rule !== 'SET NULL')
            ->map(fn ($fk) => "{$fk->t}.{$fk->c}")->unique()->values();

        // Âncoras: a cascata que deu origem ao cartão e a RESTRICT da revisão.
        $this->assertContains('commissions.user_id', $fks->all());
        $this->assertContains('commission_adjustments.created_by', $fks->all());

        $retained = collect(AccountDeletionGuard::RETAINED)->map(fn ($e) => "{$e[0]}.{$e[1]}")->unique();
        $notRetained = collect(array_keys(AccountDeletionGuard::NOT_RETAINED));

        $this->assertSame([], $retained->intersect($notRetained)->values()->all(), 'FK nas duas listas.');
        $this->assertSame([], $retained->merge($notRetained)->diff($fks)->values()->all(), 'Entrada que não é uma FK (não SET NULL) para users.');
        $this->assertSame([], $fks->diff($retained)->diff($notRetained)->values()->all(), 'FK para users sem decisão na guarda.');
    }

    /**
     * Uma tabela em NOT_RETAINED vai com a conta — e com ela, em cascata, os
     * seus filhos. Nenhum desses filhos pode ser registo de outra pessoa.
     */
    public function test_nothing_outside_the_allow_list_cascades_from_a_not_retained_table(): void
    {
        $cascadeChildren = $this->foreignKeys()
            ->filter(fn ($fk) => $fk->rule === 'CASCADE')
            ->groupBy('p')
            ->map(fn ($rows) => $rows->pluck('t')->unique()->values());

        // Âncora: a cascata conhecida está lá (Mida → mensagens).
        $this->assertContains('mida_messages', $cascadeChildren->get('mida_conversations', collect())->all());

        $reached = [];
        foreach (array_keys(AccountDeletionGuard::NOT_RETAINED) as $entry) {
            $root = explode('.', $entry)[0];
            $queue = [$root];
            $seen = [$root => true];
            while ($queue !== []) {
                $table = array_shift($queue);
                foreach ($cascadeChildren->get($table, collect()) as $child) {
                    if ($child === $root) {
                        $reached[$child] = $root; // auto-referência (respostas a perguntas)
                    }
                    if (! isset($seen[$child])) {
                        $seen[$child] = true;
                        $reached[$child] = $root;
                        $queue[] = $child;
                    }
                }
            }
        }

        $unexpected = array_diff_key($reached, self::NOT_RETAINED_CASCADE_CHILDREN);
        $this->assertSame([], $unexpected, 'Filho em cascata de uma tabela NOT_RETAINED sem decisão (tabela => raiz).');
    }
}
