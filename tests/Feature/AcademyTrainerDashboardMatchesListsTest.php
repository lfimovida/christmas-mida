<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100824 — na área do formador, o painel e as listas contam o mesmo.
 *
 * Achado no DEV (14/11): um formador sem turmas nem testes seus via no painel
 * 5 turmas, 10 formandos e 4 testes (as turmas globais, os testes do diretor e
 * os formandos dessas turmas) e as páginas Turmas/Formandos/Testes vazias.
 *
 * O resto do código já decidia o âmbito:
 * - turmas globais (formador_id null) são do formador: abre-as, inscreve
 *   pessoas nelas, marca sessões (LF-100398, LF-100495) → a lista estava mal;
 * - testes do diretor (formador_id null) vê-os, com a chave (Q9 do André,
 *   07/11) → a lista estava mal;
 * - a ficha do formando só abre para formandos das turmas DELE (LF-100410),
 *   não das globais → o número do painel estava mal.
 */
class AcademyTrainerDashboardMatchesListsTest extends TestCase
{
    use RefreshDatabase;

    private AcademyTrainer $me;

    private AcademyTrainer $other;

    private AcademyModule $module;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();

        foreach (['AcademyDirector', 'CEO', 'SuperAdmin', 'Trainer', 'Trainee'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->me = $this->trainerRecord();
        $this->other = $this->trainerRecord();
        $this->module = AcademyModule::create(['nome' => 'Módulo LF-100824', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);
    }

    public function test_global_classes_are_listed_and_counted_alike(): void
    {
        $global = $this->makeClass(null);
        $mine = $this->makeClass($this->me->id);
        $others = $this->makeClass($this->other->id);

        $listed = $this->ids($this->actingAs($this->me->user)->get(route('academy.trainer.classes.index'))->assertOk(), 'classes');
        $stats = $this->dashboardStats();

        $this->assertEqualsCanonicalizing([$global->id, $mine->id], $listed);
        $this->assertNotContains($others->id, $listed);
        $this->assertSame(count($listed), $stats['my_classes_count']);
    }

    public function test_director_quizzes_are_listed_and_counted_alike(): void
    {
        $director = $this->quiz(null);
        $mine = $this->quiz($this->me->id);
        $others = $this->quiz($this->other->id);

        $listed = $this->ids($this->actingAs($this->me->user)->get(route('academy.trainer.quizzes.index'))->assertOk(), 'quizzes');
        $stats = $this->dashboardStats();

        $this->assertEqualsCanonicalizing([$director->id, $mine->id], $listed);
        $this->assertNotContains($others->id, $listed);
        $this->assertSame(count($listed), $stats['my_quizzes_count']);
    }

    public function test_trainee_count_matches_the_trainees_whose_file_the_trainer_can_open(): void
    {
        $inMine = $this->trainee('Marta Minha');
        $inGlobal = $this->trainee('Gil Global');
        $inOthers = $this->trainee('Olga Outra');
        $this->enroll($this->makeClass($this->me->id), $inMine);
        $this->enroll($this->makeClass(null), $inGlobal);
        $this->enroll($this->makeClass($this->other->id), $inOthers);

        $listed = $this->ids($this->actingAs($this->me->user)->get(route('academy.trainer.trainees.index'))->assertOk(), 'trainees');
        $stats = $this->dashboardStats();

        $this->assertSame([$inMine->id], $listed);
        $this->assertSame(1, $stats['my_trainees_count']);
        // O número do painel é o conjunto cuja ficha abre: a do formando de uma
        // turma global continua fechada (LF-100410; alargar = decisão do André).
        $this->get(route('academy.trainer.trainees.show', $inMine->id))->assertOk();
        $this->get(route('academy.trainer.trainees.show', $inGlobal->id))->assertRedirect();
    }

    public function test_the_director_lists_are_unchanged(): void
    {
        $director = $this->userWithRole('AcademyDirector');
        $quizzes = [$this->quiz(null)->id, $this->quiz($this->me->id)->id, $this->quiz($this->other->id)->id];

        $listed = $this->ids($this->actingAs($director)->get(route('academy.quizzes.index'))->assertOk(), 'quizzes');

        $this->assertEqualsCanonicalizing($quizzes, $listed);
    }

    // ------------------------------------------------------------- helpers

    private function dashboardStats(): array
    {
        $response = $this->get(route('academy.trainer.dashboard'))->assertOk();

        return json_decode(json_encode($response->viewData('page')['props']['stats']), true);
    }

    private function ids(TestResponse $response, string $prop): array
    {
        $items = json_decode(json_encode($response->viewData('page')['props'][$prop]), true);

        return array_map(fn ($item) => (int) $item['id'], array_values($items));
    }

    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    private function trainerRecord(): AcademyTrainer
    {
        // Dar o papel Trainer já cria a ficha (observer): firstOrCreate.
        return AcademyTrainer::firstOrCreate(['user_id' => $this->userWithRole('Trainer')->id], ['is_active' => true]);
    }

    private function makeClass(?int $formadorId): AcademyClass
    {
        return AcademyClass::create(['nome' => 'Turma '.($formadorId ?? 'global'), 'tipo' => 'consultor', 'formador_id' => $formadorId, 'status' => 'scheduled']);
    }

    private function trainee(string $name): AcademyTrainee
    {
        $user = $this->userWithRole('Trainee', ['name' => $name]);
        $candidate = AcademyCandidate::create([
            'nome_completo' => $name, 'email' => $user->email, 'contacto' => '910000000', 'status' => 'registered',
        ]);

        return AcademyTrainee::create([
            'candidate_id' => $candidate->id, 'user_id' => $user->id, 'status' => 'registered', 'registration_date' => now()->toDateString(),
        ]);
    }

    private function enroll(AcademyClass $class, AcademyTrainee $trainee): void
    {
        AcademyClassEnrollment::create([
            'class_id' => $class->id, 'trainee_id' => $trainee->id, 'enrollment_date' => now(),
            'attendance_count' => 0, 'absences_count' => 0, 'status' => 'enrolled',
        ]);
    }

    private function quiz(?int $formadorId): AcademyQuiz
    {
        return AcademyQuiz::create([
            'module_id' => $this->module->id, 'formador_id' => $formadorId,
            'titulo' => 'Teste LF-100824', 'pontuacao_maxima' => 10, 'is_active' => true,
        ]);
    }
}
