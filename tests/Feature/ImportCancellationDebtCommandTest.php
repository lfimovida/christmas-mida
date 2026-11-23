<?php

namespace Tests\Feature;

use App\Models\CancellationDebtBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100903 (audit round 4, commission inputs): `import:cancellation-debt`
 * loads historical cancellation debt into the running balance that later
 * months deduct from. Mutants I1-I4 survived every test: nothing covered
 * the command. Each test here kills one of them.
 */
class ImportCancellationDebtCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $csv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->csv = tempnam(sys_get_temp_dir(), 'debt').'.csv';
    }

    protected function tearDown(): void
    {
        @unlink($this->csv);
        parent::tearDown();
    }

    private function csv(string $body): string
    {
        file_put_contents($this->csv, "agent_code,amount,description\n".$body);

        return $this->csv;
    }

    private function agent(string $code): User
    {
        return User::factory()->create(['agent_code' => $code]);
    }

    /** I1: the new entry adds to the balance already there, it does not replace it. */
    public function test_an_import_adds_to_the_existing_balance(): void
    {
        $u = $this->agent('A100');
        CancellationDebtBalance::create(['user_id' => $u->id, 'entry_type' => 'imported', 'amount' => 40, 'balance_after' => 40, 'description' => 'antes']);

        $this->artisan('import:cancellation-debt', ['path' => $this->csv("A100,25.50,Dívida 2025\n"), '--force' => true])->assertSuccessful();

        $last = CancellationDebtBalance::where('user_id', $u->id)->orderByDesc('id')->first();
        $this->assertSame([25.5, 65.5], [(float) $last->amount, (float) $last->balance_after]);
    }

    /** I3: a Portuguese decimal comma is read as a decimal, not truncated to the integer part. */
    public function test_a_decimal_comma_amount_is_read_in_full(): void
    {
        $u = $this->agent('A200');

        $this->artisan('import:cancellation-debt', ['path' => $this->csv("A200,\"12,75\",Dívida\n"), '--force' => true])->assertSuccessful();

        $this->assertSame(12.75, (float) CancellationDebtBalance::where('user_id', $u->id)->sole()->amount);
    }

    /** I4: a zero amount is no debt and is skipped. */
    public function test_a_zero_amount_is_skipped(): void
    {
        $u = $this->agent('A300');

        $this->artisan('import:cancellation-debt', ['path' => $this->csv("A300,0,Nada\n"), '--force' => true])
            ->expectsOutputToContain('Imported: 0, Skipped: 1')->assertSuccessful();

        $this->assertSame(0, CancellationDebtBalance::where('user_id', $u->id)->count());
    }

    /** I2: re-running the same CSV (confirming the prompt, no --force) does not count the debt twice. */
    public function test_re_running_the_same_file_does_not_double_the_debt(): void
    {
        $u = $this->agent('A400');
        $path = $this->csv("A400,30,Dívida 2024\n");

        $this->artisan('import:cancellation-debt', ['path' => $path])->expectsConfirmation('Proceed with import?', 'yes')->assertSuccessful();
        $this->artisan('import:cancellation-debt', ['path' => $path])->expectsConfirmation('Proceed with import?', 'yes')
            ->expectsOutputToContain('Duplicates: 1')->assertSuccessful();

        $this->assertSame(1, CancellationDebtBalance::where('user_id', $u->id)->count());
        $this->assertSame(30.0, (float) CancellationDebtBalance::where('user_id', $u->id)->sole()->balance_after);
    }
}
