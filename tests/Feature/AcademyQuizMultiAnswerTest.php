<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyModule;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyQuizQuestion;
use App\Models\AcademyQuizQuestionOption;
use App\Models\AcademyTrainee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100225 — perguntas com várias opções certas: o formando responde com
 * caixas de seleção e a correção é tudo-ou-nada sobre o CONJUNTO escolhido.
 */
class AcademyQuizMultiAnswerTest extends TestCase
{
    use RefreshDatabase;

    private AcademyTrainee $trainee;

    private AcademyClassEnrollment $enrollment;

    private AcademyQuiz $quiz;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['AcademyDirector', 'Trainee', 'Trainer', 'FinancialDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $module = AcademyModule::create(['nome' => 'Módulo 1', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true]);
        $class = AcademyClass::create(['nome' => 'Turma A', 'tipo' => 'consultor', 'status' => 'in_progress']);

        $user = User::factory()->create();
        $user->assignRole('Trainee');
        $candidate = AcademyCandidate::create([
            'nome_completo' => $user->name, 'email' => $user->email, 'contacto' => '910000000', 'status' => 'registered',
        ]);
        $this->trainee = AcademyTrainee::create([
            'candidate_id' => $candidate->id, 'user_id' => $user->id, 'class_id' => $class->id,
            'registration_date' => now()->toDateString(), 'status' => 'in_training',
        ]);
        $this->enrollment = AcademyClassEnrollment::create([
            'class_id' => $class->id, 'trainee_id' => $this->trainee->id, 'enrollment_date' => now()->toDateString(),
            'status' => 'enrolled', 'attendance_count' => 0, 'absences_count' => 0,
        ]);
        $this->quiz = AcademyQuiz::create(['module_id' => $module->id, 'titulo' => 'Teste M1', 'pontuacao_maxima' => 10, 'is_active' => true]);
    }

    /** @return array{0: AcademyQuizQuestion, 1: array<string, AcademyQuizQuestionOption>} */
    private function multi(int $points = 10): array
    {
        $q = AcademyQuizQuestion::create(['quiz_id' => $this->quiz->id, 'pergunta' => 'Quais?', 'tipo' => 'multiple_choice', 'ordem' => 0, 'pontuacao' => $points]);
        $o = [];
        foreach ([['a', true], ['b', true], ['c', false], ['d', false]] as $i => [$k, $ok]) {
            $o[$k] = AcademyQuizQuestionOption::create(['question_id' => $q->id, 'opcao' => strtoupper($k), 'is_correct' => $ok, 'ordem' => $i]);
        }

        return [$q, $o];
    }

    private function attempt(): AcademyQuizAttempt
    {
        return AcademyQuizAttempt::create([
            'quiz_id' => $this->quiz->id, 'trainee_id' => $this->trainee->id, 'enrollment_id' => $this->enrollment->id,
            'started_at' => now(), 'status' => 'in_progress',
        ]);
    }

    private function submit(AcademyQuizAttempt $attempt, array $answers): void
    {
        $this->actingAs($this->trainee->user)
            ->post(route('academy.trainee.quiz-attempts.submit', $attempt->id), ['answers' => $answers])
            ->assertRedirect(route('academy.trainee.quiz-attempts.show', $attempt->id));
    }

    public function test_choosing_exactly_the_correct_set_earns_the_points_and_stores_the_set(): void
    {
        [$q, $o] = $this->multi();
        $attempt = $this->attempt();

        // Fora de ordem, para provar que o conjunto é comparado e não a sequência.
        $this->submit($attempt, [['question_id' => $q->id, 'selected_option_ids' => [$o['b']->id, $o['a']->id]]]);

        $attempt->refresh();
        $this->assertEquals(10, (float) $attempt->score);
        $this->assertSame('graded', $attempt->status);
        $answer = $attempt->answers()->firstOrFail();
        $this->assertTrue($answer->is_correct);
        $this->assertSame([$o['a']->id, $o['b']->id], $answer->selected_option_ids);
    }

    public function test_an_incomplete_or_excessive_set_earns_nothing(): void
    {
        [$q, $o] = $this->multi();

        foreach ([[$o['a']->id], [$o['a']->id, $o['b']->id, $o['c']->id], [$o['c']->id, $o['d']->id], []] as $ids) {
            $attempt = $this->attempt();
            $this->submit($attempt, [['question_id' => $q->id, 'selected_option_ids' => $ids]]);

            $attempt->refresh();
            $this->assertEquals(0, (float) $attempt->score, 'set '.json_encode($ids));
            $this->assertFalse((bool) $attempt->answers()->firstOrFail()->is_correct);
        }
    }

    public function test_a_single_answer_question_ignores_a_forged_option_set(): void
    {
        $q = AcademyQuizQuestion::create(['quiz_id' => $this->quiz->id, 'pergunta' => 'Uma?', 'tipo' => 'multiple_choice', 'ordem' => 0, 'pontuacao' => 10]);
        $right = AcademyQuizQuestionOption::create(['question_id' => $q->id, 'opcao' => 'Certa', 'is_correct' => true, 'ordem' => 0]);
        $wrong = AcademyQuizQuestionOption::create(['question_id' => $q->id, 'opcao' => 'Errada', 'is_correct' => false, 'ordem' => 1]);
        $attempt = $this->attempt();

        $this->submit($attempt, [['question_id' => $q->id, 'selected_option_id' => $wrong->id, 'selected_option_ids' => [$right->id]]]);

        $this->assertEquals(0, (float) $attempt->fresh()->score);
        $this->assertNull($attempt->answers()->firstOrFail()->selected_option_ids);
    }

    public function test_the_take_page_flags_multi_answer_questions_without_leaking_the_key(): void
    {
        [$q] = $this->multi();
        $attempt = $this->attempt();

        $response = $this->actingAs($this->trainee->user)->get(route('academy.trainee.quiz-attempts.take', $attempt->id));

        $response->assertOk();
        $questions = $response->viewData('page')['props']['quiz']['questions'];
        $this->assertTrue($questions[0]['allows_multiple']);
        $this->assertArrayNotHasKey('is_correct', $questions[0]['options'][0]);
    }

    public function test_other_ticked_with_a_regular_option_goes_to_the_trainer_who_can_grade_it(): void
    {
        [$q, $o] = $this->multi();
        // «Outra» criada por último: tem o id MAIS ALTO do conjunto escolhido.
        $other = AcademyQuizQuestionOption::create(['question_id' => $q->id, 'opcao' => 'Outra', 'is_correct' => false, 'is_other_option' => true, 'ordem' => 9]);
        $attempt = $this->attempt();

        $this->submit($attempt, [['question_id' => $q->id, 'selected_option_ids' => [$o['a']->id, $other->id], 'text_answer' => 'Depende.']]);

        $attempt->refresh();
        $this->assertSame('completed', $attempt->status);
        $answer = $attempt->answers()->firstOrFail();
        $this->assertNull($answer->is_correct);
        // É a «Outra» que o ecrã do formador e o grade() procuram.
        $this->assertSame($other->id, (int) $answer->selected_option_id);
        $this->assertTrue($answer->selectedOption->is_other_option);

        Role::findOrCreate('AcademyDirector', 'web');
        $director = User::factory()->create();
        $director->assignRole('AcademyDirector');
        $this->actingAs($director)
            ->post(route('academy.trainer.quiz-attempts.grade', $attempt->id), [
                'answers' => [['answer_id' => $answer->id, 'pontuacao_obtida' => 6]],
                'final_score' => 6,
            ])
            ->assertSessionDoesntHaveErrors();

        $this->assertSame('graded', $attempt->fresh()->status);
        $this->assertEquals(6, (float) $answer->fresh()->pontuacao_obtida);
    }

    public function test_a_stale_tab_sending_one_option_keeps_it_as_a_one_element_set(): void
    {
        [$q, $o] = $this->multi();
        $attempt = $this->attempt();

        $this->submit($attempt, [['question_id' => $q->id, 'selected_option_id' => $o['a']->id]]);

        $answer = $attempt->answers()->firstOrFail();
        $this->assertSame([$o['a']->id], $answer->selected_option_ids);
        $this->assertSame($o['a']->id, (int) $answer->selected_option_id);
        $this->assertFalse((bool) $answer->is_correct);
    }

    public function test_the_review_command_lists_old_single_answers_and_changes_nothing(): void
    {
        [$q, $o] = $this->multi();
        $old = $this->attempt();
        $old->answers()->create(['question_id' => $q->id, 'selected_option_id' => $o['a']->id, 'is_correct' => false, 'pontuacao_obtida' => 0]);
        $old->update(['status' => 'graded', 'score' => 0]);

        $this->artisan('academia:tentativas-multirresposta')
            ->expectsOutputToContain('1 resposta(s) para rever')
            ->assertExitCode(0);

        $this->assertSame('graded', $old->fresh()->status);
        $this->assertEquals(0, (float) $old->fresh()->score);
    }
}
