<?php

namespace Tests\Feature;

use App\Models\AcademyClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-328 — "Criação de Turma: ao editar a turma as datas definidas
 * anteriormente desaparecem".
 *
 * Root cause: the edit form seeded the native <input type="date"> fields with
 * the model's full ISO serialization (e.g. 2026-03-02T00:00:00.000000Z). The
 * browser rejects that value, the inputs rendered empty, and saving the form
 * cleared both dates (nullable validation happily nulled them). Fixed in
 * PR #76 by slicing to YYYY-MM-DD in Academy/Classes/Edit.jsx before seeding
 * the inputs. These tests pin the contract both sides rely on so the bug
 * cannot silently come back.
 */
class AcademyClassEditDatesTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('AcademyDirector', 'web');
        // AcademyTrainer::selectableInstructors() (edit page) resolves the
        // Trainer role and throws if it does not exist yet.
        Role::findOrCreate('Trainer', 'web');
        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');
    }

    private function makeClass(): AcademyClass
    {
        return AcademyClass::create([
            'nome' => 'Turma de Março',
            'tipo' => 'consultor',
            'start_date' => '2026-03-02',
            'end_date' => '2026-03-27',
            'status' => 'scheduled',
        ]);
    }

    /**
     * The edit page must serialize the dates so that the form's
     * String(value).slice(0, 10) yields the stored YYYY-MM-DD — the exact
     * contract Edit.jsx uses to prefill the native date inputs.
     */
    public function test_edit_page_serializes_dates_so_the_form_can_prefill_them(): void
    {
        $class = $this->makeClass();

        $this->actingAs($this->director)
            ->get(route('academy.classes.edit', $class->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Academy/Classes/Edit')
                ->where('class.start_date', fn ($v) => substr((string) $v, 0, 10) === '2026-03-02')
                ->where('class.end_date', fn ($v) => substr((string) $v, 0, 10) === '2026-03-27'));
    }

    /**
     * Editing something else (here: the name) with the date fields untouched
     * must keep the previously-set dates — the original LF-328 symptom was
     * exactly this flow nulling both dates.
     */
    public function test_updating_without_touching_the_dates_keeps_them(): void
    {
        $class = $this->makeClass();

        // Exactly what Edit.jsx submits when only the name changes: the date
        // fields carry the prefilled YYYY-MM-DD values.
        $this->actingAs($this->director)
            ->patch(route('academy.classes.update', $class->id), [
                'nome' => 'Turma de Março (renomeada)',
                'tipo' => 'consultor',
                'formador_id' => null,
                'additional_trainer_ids' => [],
                'start_date' => '2026-03-02',
                'end_date' => '2026-03-27',
                'status' => 'scheduled',
            ])
            ->assertRedirect(route('academy.classes.show', $class->id));

        $class->refresh();
        $this->assertSame('Turma de Março (renomeada)', $class->nome);
        $this->assertSame('2026-03-02', $class->start_date?->toDateString());
        $this->assertSame('2026-03-27', $class->end_date?->toDateString());
    }

    /**
     * Defence in depth: if the form ever regresses to posting the raw ISO
     * serialization again, the backend must still store the right dates —
     * never silently drop them.
     */
    public function test_full_iso_serialized_dates_are_not_silently_dropped_on_update(): void
    {
        $class = $this->makeClass();

        $this->actingAs($this->director)
            ->patch(route('academy.classes.update', $class->id), [
                'nome' => 'Turma de Março',
                'tipo' => 'consultor',
                'start_date' => '2026-03-02T00:00:00.000000Z',
                'end_date' => '2026-03-27T00:00:00.000000Z',
                'status' => 'scheduled',
            ])
            ->assertRedirect(route('academy.classes.show', $class->id));

        $class->refresh();
        $this->assertSame('2026-03-02', $class->start_date?->toDateString());
        $this->assertSame('2026-03-27', $class->end_date?->toDateString());
    }
}
