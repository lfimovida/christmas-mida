<?php

namespace Tests\Feature;

use App\Models\Commission;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * LF-100433 — o `FOR UPDATE` que `CommissionToDBConverter::saveToDatabase`
 * faz às linhas do mês (LF-100421) só tranca esse mês se houver índice
 * (year, month). Sem ele o InnoDB percorre a tabela e, em REPEATABLE READ,
 * tranca todas as linhas: marcar como pago / carregar recibo de outro mês
 * ficava à espera da geração.
 *
 * As linhas têm a mesma distribuição que dev tinha a 30/09 (dump de prod,
 * 71 comissões em cinco meses de 2026), para o optimizador decidir sobre a
 * forma real da tabela e não sobre uma tabela de brinquedo.
 */
class CommissionYearMonthIndexTest extends TestCase
{
    use RefreshDatabase;

    private const YEAR = 2026;

    /** mês => número de comissões (dev, 30/09). */
    private const DISTRIBUTION = [3 => 14, 4 => 16, 5 => 17, 6 => 10, 7 => 14];

    /** O mês que a «geração» tranca; maio é o vizinho que não pode esperar. */
    private const LOCKED_MONTH = 6;

    private const NEIGHBOUR_MONTH = 5;

    /** @var list<int> */
    private array $committedIds = [];

    protected function tearDown(): void
    {
        // lock_b primeiro: desligar desfaz a transacção que um assert falhado
        // deixou aberta e solta os locks — senão o DELETE abaixo esperava por
        // eles, falhava, e as 71 linhas commitadas ficavam para os testes
        // seguintes (revisão A).
        DB::purge('lock_b');
        if ($this->committedIds !== []) {
            DB::connection('lock_a')->rollBack(0);
            DB::connection('lock_a')->table('commissions')->whereIn('id', $this->committedIds)->delete();
        }
        DB::purge('lock_a');

        parent::tearDown();
    }

    /** O mesmo scope que o conversor usa (sem o `->pluck`). */
    private function generationLockQuery(?string $connection = null)
    {
        return Commission::on($connection ?? config('database.default'))
            ->forMonth(self::YEAR, self::LOCKED_MONTH)
            ->lockForUpdate();
    }

    /**
     * Duas ligações extra à MESMA BD de testes. As linhas têm de estar
     * COMMITADAS para a segunda ligação as ver — a transacção do
     * RefreshDatabase não serve — por isso são gravadas em `lock_a` e
     * apagadas no tearDown. FK desligadas nessa sessão: user_id e
     * commission_status_id não interessam a um teste de locks.
     *
     * @return array<int, list<int>>  mês => ids
     */
    private function seedCommitted(): array
    {
        $default = config('database.default');
        config([
            'database.connections.lock_a' => config("database.connections.{$default}"),
            'database.connections.lock_b' => config("database.connections.{$default}"),
        ]);

        $a = DB::connection('lock_a');
        $a->statement('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $a->statement('SET SESSION innodb_lock_wait_timeout = 5');

        $byMonth = [];
        $user = 900000;
        foreach (self::DISTRIBUTION as $month => $count) {
            for ($i = 0; $i < $count; $i++) {
                $id = $a->table('commissions')->insertGetId([
                    'year' => self::YEAR,
                    'month' => $month,
                    'user_id' => ++$user,
                    'commission_status_id' => 900000,
                    'total_api' => 1000,
                    'gross_commission' => 321.87,
                    'retention_fund' => 0,
                    'net_amount' => 321.87,
                    'commission_refund_total' => 0,
                    'total_charged' => 0,
                    'cancellation_debt_created' => 0,
                    'cancellation_debt_deducted' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $byMonth[$month][] = $id;
                $this->committedIds[] = $id;
            }
        }
        $a->statement('ANALYZE TABLE commissions');

        return $byMonth;
    }

    public function test_the_generation_lock_query_reads_through_the_year_month_index(): void
    {
        $this->assertTrue(Schema::hasIndex('commissions', ['year', 'month']), 'commissions não tem índice (year, month).');

        $this->seedCommitted();
        $query = $this->generationLockQuery('lock_a');
        $plan = DB::connection('lock_a')->select('EXPLAIN ' . $query->toSql(), $query->getBindings());

        // Âncora: o plano é mesmo o da tabela commissions.
        $this->assertSame('commissions', $plan[0]->table);
        $this->assertSame('commissions_year_month_index', $plan[0]->key, 'O FOR UPDATE da geração não usa o índice: '.json_encode($plan));
        $this->assertLessThan(array_sum(self::DISTRIBUTION), (int) $plan[0]->rows);
    }

    public function test_locking_one_month_does_not_block_a_write_to_the_neighbour_month(): void
    {
        $byMonth = $this->seedCommitted();

        $a = DB::connection('lock_a');
        $b = DB::connection('lock_b');
        $b->statement('SET SESSION innodb_lock_wait_timeout = 1');

        // A «geração» de junho tranca o mês e fica com a transacção aberta.
        $a->beginTransaction();
        $locked = $this->generationLockQuery('lock_a')->pluck('id')->all();
        $this->assertCount(self::DISTRIBUTION[self::LOCKED_MONTH], $locked);

        // Âncora: o lock existe — escrever numa comissão de junho espera e desiste.
        $b->beginTransaction();
        try {
            $b->table('commissions')->where('id', $byMonth[self::LOCKED_MONTH][0])->update(['net_amount' => 1]);
            $this->fail('Uma comissão do mês trancado foi alterada: o FOR UPDATE não trancou nada.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Lock wait timeout', $e->getMessage());
        }
        $b->rollBack();

        // Maio (o recibo de um agente, o «marcar como pago») não espera.
        $b->beginTransaction();
        $updated = $b->table('commissions')->where('id', $byMonth[self::NEIGHBOUR_MONTH][0])->update(['net_amount' => 1]);
        $b->rollBack();
        $this->assertSame(1, $updated);

        $a->rollBack();
    }
}
