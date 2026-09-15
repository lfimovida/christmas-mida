<?php

namespace Tests\Feature;

use App\Models\AcademyClass;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
