<?php

namespace Tests\Feature;

use App\Models\AcademyClass;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * LF-16 — a turma deve transitar sozinha de "Agendada" (scheduled) para "Em
 * Curso" (in_progress) na data de início. Estes testes fixam essa transição e
 * as suas fronteiras.
 */
class AdvanceAcademyClassStatesTest extends TestCase
{
    use RefreshDatabase;

    private function makeClass(string $status, ?string $startDate, ?string $endDate = null): AcademyClass
    {
        return AcademyClass::create([
            'nome' => "Turma {$status}",
            'tipo' => 'consultor',
            'status' => $status,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]);
    }

    public function test_a_scheduled_class_whose_start_date_passed_becomes_in_progress(): void
    {
        // O caso do relatório: início já passado, ainda a decorrer.
        $class = $this->makeClass('scheduled', now()->subDays(3)->toDateString(), now()->addDays(20)->toDateString());

        $this->artisan('academy:advance-class-states')->assertSuccessful();

        $this->assertSame('in_progress', $class->fresh()->status);
    }

    public function test_a_class_starting_today_becomes_in_progress(): void
    {
        $class = $this->makeClass('scheduled', now()->toDateString());

        $this->artisan('academy:advance-class-states')->assertSuccessful();

        $this->assertSame('in_progress', $class->fresh()->status);
    }

    public function test_a_scheduled_class_starting_in_the_future_stays_scheduled(): void
    {
        $class = $this->makeClass('scheduled', now()->addDays(5)->toDateString());

        $this->artisan('academy:advance-class-states')->assertSuccessful();

        $this->assertSame('scheduled', $class->fresh()->status);
    }

    public function test_cancelled_and_completed_classes_are_left_untouched(): void
    {
        $cancelled = $this->makeClass('cancelled', now()->subDays(10)->toDateString());
        $completed = $this->makeClass('completed', now()->subDays(10)->toDateString());

        $this->artisan('academy:advance-class-states')->assertSuccessful();

        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertSame('completed', $completed->fresh()->status);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $class = $this->makeClass('scheduled', now()->subDay()->toDateString());

        $this->artisan('academy:advance-class-states --dry-run')->assertSuccessful();

        $this->assertSame('scheduled', $class->fresh()->status);
    }

    public function test_a_class_without_a_start_date_is_ignored(): void
    {
        $class = $this->makeClass('scheduled', null);

        $this->artisan('academy:advance-class-states')->assertSuccessful();

        $this->assertSame('scheduled', $class->fresh()->status);
    }

    /**
     * LF-100237 — o «hoje» da turma é o de Lisboa. Num contentor em UTC, às
     * 00:30 de Lisboa de 16/07 ainda são 23:30 de 15/07: a turma que começa a
     * 16/07 tem de arrancar já, e a que começa a 17/07 ainda não.
     */
    public function test_start_day_is_decided_in_lisbon_even_when_the_app_runs_in_utc(): void
    {
        $previousPhpTimezone = date_default_timezone_get();
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');

        try {
            $this->travelTo(Carbon::parse('2026-07-15 23:30:00', 'UTC'));

            $startsToday = $this->makeClass('scheduled', '2026-07-16');
            $startsTomorrow = $this->makeClass('scheduled', '2026-07-17');

            $this->artisan('academy:advance-class-states')->assertSuccessful();

            $this->assertSame('in_progress', $startsToday->fresh()->status);
            $this->assertSame('scheduled', $startsTomorrow->fresh()->status);
        } finally {
            date_default_timezone_set($previousPhpTimezone);
        }
    }

    /**
     * De hora a hora, em Lisboa: uma corrida perdida (deploy) ou uma turma
     * criada com a data de início já passada não esperam pelo dia seguinte.
     */
    public function test_the_command_is_scheduled_hourly_in_lisbon(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $e) => str_contains((string) $e->command, 'academy:advance-class-states'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('10 * * * *', $event->expression);
        $this->assertSame('Europe/Lisbon', $event->timezone);
        $this->assertTrue($event->onOneServer);
        // Uma corrida morta a meio não pode bloquear as seguintes durante 24 h.
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    /**
     * Uma turma esquecida em «Agendada» cujo fim já passou não passa a «Em
     * Curso» meses depois; a que termina hoje ainda arranca. «Hoje» é o de
     * Lisboa: o relógio fica às 23:30 UTC de 15/07 (00:30 de Lisboa de 16/07)
     * com a app em UTC, a hora em que o dia do contentor e o de Lisboa diferem.
     */
    public function test_a_scheduled_class_that_already_ended_is_left_alone(): void
    {
        $previousPhpTimezone = date_default_timezone_get();
        config(['app.timezone' => 'UTC']);
        date_default_timezone_set('UTC');

        try {
            $this->travelTo(Carbon::parse('2026-07-15 23:30:00', 'UTC'));

            $endsToday = $this->makeClass('scheduled', '2026-07-06', '2026-07-16');
            $endedYesterday = $this->makeClass('scheduled', '2026-07-06', '2026-07-15');
            $endedLongAgo = $this->makeClass('scheduled', '2026-01-12', '2026-01-21');

            $this->artisan('academy:advance-class-states')
                ->expectsOutputToContain("Turma #{$endedLongAgo->id}")
                ->assertSuccessful();

            $this->assertSame('in_progress', $endsToday->fresh()->status);
            $this->assertSame('scheduled', $endedYesterday->fresh()->status);
            $this->assertSame('scheduled', $endedLongAgo->fresh()->status);
        } finally {
            date_default_timezone_set($previousPhpTimezone);
        }
    }
}
