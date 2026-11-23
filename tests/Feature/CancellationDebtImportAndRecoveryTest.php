<?php

namespace Tests\Feature;

use App\Models\CancellationDebtBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100954 (auditoria de testes, ronda 8): o import CSV da dívida histórica
 * (Comissões → Dívida de cancelados → Importar) e o abate manual lêem o saldo
 * corrente da ÚLTIMA linha do razão do consultor. Nenhum teste chamava
 * importCsv(): com o saldo anterior ignorado, a vírgula decimal lida como
 * ponto, o BOM do Excel por tirar, os cabeçalhos em português esquecidos ou a
 * deteção de duplicados desligada, a suite ficava verde. Cada teste abaixo cai
 * com a respetiva mutação (lista em /root/Shared/lf-team/audit8/mutants8.py).
 */
class CancellationDebtImportAndRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $agent;
    private User $otherAgent;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'FinancialDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ceo = User::factory()->create();
        $this->ceo->assignRole('CEO');

        $this->agent = User::factory()->create(['agent_code' => 'A100']);
        $this->agent->assignRole('Consultant');

        $this->otherAgent = User::factory()->create(['agent_code' => 'B200']);
        $this->otherAgent->assignRole('Consultant');
    }

    private function entry(User $user, string $type, float $amount, float $balanceAfter, string $description): CancellationDebtBalance
    {
        return CancellationDebtBalance::create([
            'user_id' => $user->id,
            'entry_type' => $type,
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'description' => $description,
        ]);
    }

    private function import(string $csv, bool $force = false)
    {
        return $this->actingAs($this->ceo)->post(route('cancellation-debt.import-csv'), array_filter([
            'file' => UploadedFile::fake()->createWithContent('divida.csv', $csv),
            'force' => $force ? '1' : null,
        ]));
    }

    /** @return array<int, array{0: float, 1: float, 2: string}> amount, balance_after, description */
    private function ledger(User $user): array
    {
        return CancellationDebtBalance::where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn ($e) => [(float) $e->amount, (float) $e->balance_after, $e->description])
            ->all();
    }

    private function assertResult(array $expected): \Closure
    {
        return function (array $result) use ($expected) {
            foreach ($expected as $key => $value) {
                $this->assertSame($value, $result[$key], "import_result.{$key}");
            }

            return true;
        };
    }

    // ── Import CSV ──────────────────────────────────────────────────────

    public function test_an_imported_row_adds_to_the_balance_the_agent_already_has(): void
    {
        $this->entry($this->agent, 'imported', 100.0, 100.0, 'Saldo anterior');
        // Uma linha mais recente de outro consultor: o saldo de partida tem de
        // ser o DESTE consultor, não o último do razão.
        $this->entry($this->otherAgent, 'imported', 900.0, 900.0, 'Outro');

        $this->import("agent_code,amount,description\nA100,50.25,Lote 1\n")
            ->assertRedirect(route('cancellation-debt.import'))
            ->assertSessionHas('import_result', $this->assertResult(['imported' => 1, 'skipped' => 0, 'duplicates' => 0]));

        $this->assertSame([
            [100.0, 100.0, 'Saldo anterior'],
            [50.25, 150.25, 'Lote 1'],
        ], $this->ledger($this->agent));
        $this->assertSame([[900.0, 900.0, 'Outro']], $this->ledger($this->otherAgent));
    }

    /**
     * O ficheiro da Liliana vem do Excel: BOM no início, cabeçalhos em
     * português e vírgula decimal (entre aspas, porque a vírgula é também o
     * separador).
     */
    public function test_an_excel_file_with_bom_portuguese_headers_and_comma_decimals_is_read(): void
    {
        $this->import("\xEF\xBB\xBFcodigo_agente,valor,descricao\nA100,\"12,50\",Lote PT\n")
            ->assertSessionHas('import_result', $this->assertResult(['imported' => 1, 'skipped' => 0]));

        $this->assertSame([[12.5, 12.5, 'Lote PT']], $this->ledger($this->agent));
    }

    public function test_a_zero_amount_row_is_skipped(): void
    {
        $this->import("agent_code,amount,description\nA100,0,Nada\nA100,5,Algo\n")
            ->assertSessionHas('import_result', $this->assertResult(['imported' => 1, 'skipped' => 1]));

        $this->assertSame([[5.0, 5.0, 'Algo']], $this->ledger($this->agent));
    }

    public function test_a_repeated_row_is_a_duplicate_unless_forced(): void
    {
        $this->entry($this->agent, 'imported', 50.0, 50.0, 'Lote 1');
        $csv = "agent_code,amount,description\nA100,50,Lote 1\n";

        $this->import($csv)
            ->assertSessionHas('import_result', $this->assertResult(['imported' => 0, 'duplicates' => 1]));
        $this->assertCount(1, $this->ledger($this->agent));

        $this->import($csv, force: true)
            ->assertSessionHas('import_result', $this->assertResult(['imported' => 1, 'duplicates' => 0]));
        $this->assertSame([
            [50.0, 50.0, 'Lote 1'],
            [50.0, 100.0, 'Lote 1'],
        ], $this->ledger($this->agent));
    }

    public function test_same_amount_with_another_description_is_not_a_duplicate(): void
    {
        $this->entry($this->agent, 'imported', 50.0, 50.0, 'Lote 1');

        $this->import("agent_code,amount,description\nA100,50,Lote 2\n")
            ->assertSessionHas('import_result', $this->assertResult(['imported' => 1, 'duplicates' => 0]));

        $this->assertSame([
            [50.0, 50.0, 'Lote 1'],
            [50.0, 100.0, 'Lote 2'],
        ], $this->ledger($this->agent));
    }

    // ── Abate manual ────────────────────────────────────────────────────

    /**
     * O teto do abate é o saldo da ÚLTIMA linha (300 €), não o da primeira
     * (500 €) nem a soma.
     */
    public function test_recovery_is_capped_by_and_subtracted_from_the_latest_balance(): void
    {
        $this->entry($this->agent, 'imported', 500.0, 500.0, 'Saldo inicial');
        $this->entry($this->agent, 'manual_recovery', -200.0, 300.0, 'Abate 1');

        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.recover', $this->agent), ['amount' => 400])
            ->assertStatus(422);
        $this->assertCount(2, $this->ledger($this->agent));

        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.recover', $this->agent), ['amount' => 100, 'description' => 'Abate 2'])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame([-100.0, 200.0, 'Abate 2'], $this->ledger($this->agent)[2]);
        $this->assertSame(200.0, CancellationDebtBalance::latestBalanceFor($this->agent->id));
    }

    // ── Editar o saldo inicial ──────────────────────────────────────────

    /**
     * Mudar o saldo inicial reescreve o saldo corrente de TODAS as linhas
     * seguintes: 100 → 200 com um abate de 30 depois deixa a dívida em 170,
     * não nos 70 antigos.
     */
    public function test_editing_the_opening_debt_rewrites_the_running_balance_after_it(): void
    {
        $this->entry($this->agent, 'imported', 100.0, 100.0, 'Saldo inicial');
        $this->entry($this->agent, 'manual_recovery', -30.0, 70.0, 'Abate');

        $this->actingAs($this->ceo)
            ->postJson(route('cancellation-debt.opening-balances', $this->agent), ['opening_debt' => 200])
            ->assertOk()
            ->assertJsonPath('opening_debt', 200)
            ->assertJsonPath('debt_balance', 170);

        $this->assertSame([[200.0, 200.0], [-30.0, 170.0]], array_map(
            fn ($row) => [$row[0], $row[1]],
            $this->ledger($this->agent)
        ));
    }

    // ── O razão: saldo corrente nunca negativo, correções ao cêntimo ──────

    public function test_a_negative_stored_balance_reads_as_no_debt(): void
    {
        $this->entry($this->agent, 'manual_recovery', -50.0, -50.0, 'Linha antiga com saldo negativo');

        $this->assertSame(0.0, CancellationDebtBalance::latestBalanceFor($this->agent->id));
    }

    /**
     * Um abate maior do que a dívida deixa-a a 0, não a -50: a dívida que
     * entra a seguir (40 €) é 40 €, não -10 €.
     */
    public function test_recalculating_clamps_the_running_balance_at_zero(): void
    {
        $this->entry($this->agent, 'imported', 100.0, 0.0, 'Saldo inicial');
        $this->entry($this->agent, 'manual_recovery', -150.0, 0.0, 'Abate a mais');
        $this->entry($this->agent, 'debt_created', 40.0, 0.0, 'Anulação');

        CancellationDebtBalance::recalculateBalancesFor($this->agent->id);

        $this->assertSame([100.0, 0.0, 40.0], array_column($this->ledger($this->agent), 1));
    }

    public function test_recalculating_fixes_a_balance_that_is_off_by_cents(): void
    {
        $this->entry($this->agent, 'imported', 100.0, 100.0, 'Saldo inicial');
        $this->entry($this->agent, 'manual_recovery', -30.0, 70.5, 'Abate');

        CancellationDebtBalance::recalculateBalancesFor($this->agent->id);

        $this->assertSame([100.0, 70.0], array_column($this->ledger($this->agent), 1));
    }

    /** Com duas linhas de saldo inicial, o saldo inicial mostrado é o da mais recente. */
    public function test_the_opening_debt_shown_is_the_latest_imported_row(): void
    {
        $this->entry($this->agent, 'imported', 100.0, 100.0, 'Saldo inicial antigo');
        $this->entry($this->agent, 'imported', 250.0, 350.0, 'Saldo inicial corrigido');

        $this->actingAs($this->ceo)
            ->getJson(route('cancellation-debt.summary', $this->agent))
            ->assertOk()
            ->assertJsonPath('opening_debt', 250);
    }
}
