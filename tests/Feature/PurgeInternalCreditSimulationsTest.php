<?php

namespace Tests\Feature;

use App\Models\InternalCreditSimulation;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * LF-1404 — a retenção do histórico do simulador de crédito interno
 * (credit-simulator:purge-internal-history): desligada sem prazo, apaga só o
 * que passou do prazo, e está agendada.
 */
class PurgeInternalCreditSimulationsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function row(User $user, string $when): InternalCreditSimulation
    {
        $sim = InternalCreditSimulation::create([
            'user_id' => $user->id,
            'financing_type' => 'aquisicao',
            'loan_amount' => 100000,
            'term_years' => 30,
        ]);
        $sim->forceFill(['created_at' => $when])->save();

        return $sim;
    }

    public function test_without_a_retention_period_nothing_is_deleted(): void
    {
        Carbon::setTestNow('2026-10-25 12:00:00');
        config(['credit_simulator.internal_history_retention_months' => null]);
        $user = User::factory()->create();
        $this->row($user, '2020-01-01 10:00:00');

        $this->artisan('credit-simulator:purge-internal-history')->assertSuccessful();

        $this->assertSame(1, InternalCreditSimulation::count());
        $this->assertSame(0, InternalCreditSimulation::query()->retentionDue()->count());
    }

    public function test_with_a_period_only_rows_older_than_it_are_deleted(): void
    {
        Carbon::setTestNow('2026-10-25 12:00:00');
        config(['credit_simulator.internal_history_retention_months' => 24]);
        $user = User::factory()->create();
        $old = $this->row($user, '2024-10-24 10:00:00');
        $recent = $this->row($user, '2024-10-26 10:00:00');

        $this->artisan('credit-simulator:purge-internal-history', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(2, InternalCreditSimulation::count());

        $this->artisan('credit-simulator:purge-internal-history')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    public function test_the_sweep_is_scheduled_daily(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'credit-simulator:purge-internal-history'));

        $this->assertCount(1, $events);
        $this->assertSame('30 6 * * *', $events->first()->expression);
    }
}
