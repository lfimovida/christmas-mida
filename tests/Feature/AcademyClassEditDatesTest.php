<?php

namespace Tests\Feature;

use App\Models\AcademyClass;
use App\Models\AcademyTrainer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-328 — "Criação de Turma: ao editar a turma as datas definidas
 * anteriormente desaparecem".
 *
 * Academy/Classes/Edit.jsx prefills the native <input type="date"> fields with
 * String(value).slice(0, 10) of the class dates it receives. A bare `date` cast
 * serializes Lisbon midnight converted to UTC, so in summer 2026-07-15 reached
 * the form as 2026-07-14T23:00:00Z: the form showed the previous day and every
 * save moved the class back one day. Winter dates hid it (Lisbon is UTC+0).
 *
 * These tests use a summer range and replay exactly what the form does —
 * read the edit page props, slice, submit. They run in Europe/Lisbon, the
 * timezone dev and the stagings run in (the suite's .env says UTC, where the
 * drift does not happen and only the exact-string assertion would catch it).
 */
class AcademyClassEditDatesTest extends TestCase
{
    use RefreshDatabase;

    private const WINTER = ['2026-03-02', '2026-03-27'];

    private const SUMMER = ['2026-07-15', '2026-08-28'];

    private string $previousPhpTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        // O fuso de dev e das stagings: é nele que o dia recuava no verão.
        $this->previousPhpTimezone = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Lisbon']);
        date_default_timezone_set('Europe/Lisbon');

        Role::findOrCreate('AcademyDirector', 'web');
        // AcademyTrainer::selectableInstructors() (director edit page) resolves
        // the Trainer role and throws if it does not exist yet.
        Role::findOrCreate('Trainer', 'web');
    }

    protected function tearDown(): void
    {
        // O fuso do PHP é global ao processo: não pode passar para o teste seguinte.
        date_default_timezone_set($this->previousPhpTimezone);

        parent::tearDown();
    }

    private function director(): User
    {
        $director = User::factory()->create();
        $director->assignRole('AcademyDirector');

        return $director;
    }

    private function makeClass(array $dates, ?int $formadorId = null): AcademyClass
    {
        return AcademyClass::create([
            'nome' => 'Turma de teste',
            'tipo' => 'consultor',
            'formador_id' => $formadorId,
            'start_date' => $dates[0],
            'end_date' => $dates[1],
            'status' => 'scheduled',
        ]);
    }

    /**
     * The dates the edit page hands to the form, after the form's own
     * String(value).slice(0, 10).
     */
    private function prefilledDates(string $editRoute, AcademyClass $class): array
    {
        $props = $this->get(route($editRoute, $class->id))
            ->assertOk()
            ->viewData('page')['props'];

        return [
            substr((string) $props['class']['start_date'], 0, 10),
            substr((string) $props['class']['end_date'], 0, 10),
        ];
    }

    public function test_edit_page_sends_the_stored_dates_as_plain_ymd_in_winter_and_summer(): void
    {
        $this->actingAs($this->director());

        foreach ([self::WINTER, self::SUMMER] as $dates) {
            $class = $this->makeClass($dates);

            $props = $this->get(route('academy.classes.edit', $class->id))
                ->assertOk()
                ->viewData('page')['props'];

            $this->assertSame($dates[0], $props['class']['start_date']);
            $this->assertSame($dates[1], $props['class']['end_date']);
        }
    }

    public function test_director_saving_the_prefilled_form_keeps_summer_dates(): void
    {
        $this->actingAs($this->director());
        $class = $this->makeClass(self::SUMMER);

        [$start, $end] = $this->prefilledDates('academy.classes.edit', $class);
        $this->assertSame(self::SUMMER, [$start, $end]);

        // What Edit.jsx submits when only the name changes.
        $this->patch(route('academy.classes.update', $class->id), [
            'nome' => 'Turma de teste (renomeada)',
            'tipo' => 'consultor',
            'formador_id' => null,
            'additional_trainer_ids' => [],
            'start_date' => $start,
            'end_date' => $end,
            'status' => 'scheduled',
        ])->assertRedirect(route('academy.classes.show', $class->id));

        $class->refresh();
        $this->assertSame('Turma de teste (renomeada)', $class->nome);
        $this->assertSame(self::SUMMER[0], $class->start_date->toDateString());
        $this->assertSame(self::SUMMER[1], $class->end_date->toDateString());

        // A second round trip must not drift either.
        $this->assertSame(self::SUMMER, $this->prefilledDates('academy.classes.edit', $class));
    }

    public function test_trainer_saving_the_prefilled_form_keeps_summer_dates(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Trainer');
        $trainer = AcademyTrainer::firstOrCreate(['user_id' => $user->id], ['is_active' => true]);
        $class = $this->makeClass(self::SUMMER, $trainer->id);

        $this->actingAs($user);

        [$start, $end] = $this->prefilledDates('academy.trainer.classes.edit', $class);
        $this->assertSame(self::SUMMER, [$start, $end]);

        // Edit.jsx sends the same fields for a trainer; the controller ignores
        // the roster ones in the trainer context.
        $this->patch(route('academy.trainer.classes.update', $class->id), [
            'nome' => 'Turma de teste (renomeada)',
            'tipo' => 'consultor',
            'formador_id' => $trainer->id,
            'additional_trainer_ids' => [],
            'start_date' => $start,
            'end_date' => $end,
            'status' => 'scheduled',
        ])->assertRedirect(route('academy.trainer.classes.show', $class->id));

        $class->refresh();
        $this->assertSame(self::SUMMER[0], $class->start_date->toDateString());
        $this->assertSame(self::SUMMER[1], $class->end_date->toDateString());
    }
}
