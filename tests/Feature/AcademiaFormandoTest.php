<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAttempt;
use App\Models\AcademyTrainee;
use App\Models\AcademyVideoFeedback;
use App\Models\AcademyVideoNote;
use App\Models\AcademyVideoProgress;
use App\Models\AcademyVideoQuestion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100057 — Academia, Área do Formando: Q&A dos vídeos (pergunta do formando
 * + resposta do formador, com regras de quem pode responder), privacidade das
 * Observações, feedback por vídeo e cálculo do progresso por módulo/formação.
 */
class AcademiaFormandoTest extends TestCase
{
    use RefreshDatabase;

    private User $trainee;
    private User $otherTrainee;
    private User $trainer;
    private AcademyModule $module;
    private AcademyModuleVideo $video;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Trainee', 'Trainer', 'AcademyDirector', 'CEO', 'SuperAdmin'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        $this->trainee = $this->makeTrainee('formando1@test.local');
        $this->otherTrainee = $this->makeTrainee('formando2@test.local');

        $this->trainer = User::factory()->create(['email' => 'formador@test.local']);
        $this->trainer->assignRole('Trainer');

        $this->module = AcademyModule::create([
            'nome' => 'Módulo 1 — Sobre a Empresa',
            'tipo' => 'consultor',
            'ordem' => 1,
            'is_active' => true,
        ]);

        $this->video = $this->makeVideo($this->module, 'Vídeo 1', 1);
    }

    private function makeTrainee(string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->assignRole('Trainee');

        $candidate = AcademyCandidate::create([
            'nome_completo' => 'Formando ' . $email,
            'email' => $email,
            'contacto' => '910000000',
            'cargo_pretendido' => 'Consultor',
            'status' => 'registered',
        ]);

        AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $user->id,
            'registration_date' => now()->toDateString(),
            'status' => 'in_training',
        ]);

        return $user;
    }

    private function makeVideo(AcademyModule $module, string $titulo, int $ordem): AcademyModuleVideo
    {
        return AcademyModuleVideo::create([
            'module_id' => $module->id,
            'titulo' => $titulo,
            'path' => 'academy/videos/' . uniqid() . '.mp4',
            'original_name' => $titulo . '.mp4',
            'mime_type' => 'video/mp4',
            'size' => 1000,
            'ordem' => $ordem,
        ]);
    }

    // ---------------------------------------------------------------- página

    public function test_formando_ve_a_pagina_da_formacao(): void
    {
        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.formacao'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Academy/Trainee/Formacao')
                ->where('formacao.titulo', 'Formação de Consultor')
                ->where('current.id', $this->video->id)
            );
    }

    public function test_nao_formando_nao_acede_a_formacao(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Trainer');

        // O RoleMiddleware da app redireciona não autorizados para a homepage.
        $this->actingAs($user)
            ->get(route('academy.trainee.formacao'))
            ->assertRedirect(route('homepage'));
    }

    // ------------------------------------------------------------------- Q&A

    public function test_formando_coloca_pergunta_e_todos_os_formandos_a_veem(): void
    {
        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.formacao.question', $this->video->id), [
                'body' => 'Qual é a diferença entre os produtos A e B?',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('academy_video_questions', [
            'video_id' => $this->video->id,
            'user_id' => $this->trainee->id,
            'parent_id' => null,
        ]);

        // O Q&A é partilhado — outro formando vê a pergunta no mesmo vídeo.
        $this->actingAs($this->otherTrainee)
            ->get(route('academy.trainee.formacao', $this->video->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('qa', 1)
                ->where('qa.0.body', 'Qual é a diferença entre os produtos A e B?')
                ->where('qa.0.is_mine', false)
            );
    }

    public function test_formador_responde_e_a_resposta_fica_visivel_ao_formando(): void
    {
        $question = AcademyVideoQuestion::create([
            'video_id' => $this->video->id,
            'user_id' => $this->trainee->id,
            'body' => 'Pergunta do formando',
        ]);

        $this->actingAs($this->trainer)
            ->post(route('academy.trainer.questions.reply', $question->id), [
                'body' => 'Resposta do formador',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('academy_video_questions', [
            'parent_id' => $question->id,
            'user_id' => $this->trainer->id,
        ]);

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.formacao', $this->video->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('qa.0.replies.0.body', 'Resposta do formador')
                ->where('qa.0.replies.0.author_role', 'Formador')
            );
    }

    public function test_resposta_da_diretora_da_academia_tem_etiqueta_correta(): void
    {
        $director = User::factory()->create(['email' => 'diretora@test.local']);
        $director->assignRole('AcademyDirector');

        $question = AcademyVideoQuestion::create([
            'video_id' => $this->video->id,
            'user_id' => $this->trainee->id,
            'body' => 'Pergunta do formando',
        ]);

        $this->actingAs($director)
            ->post(route('academy.trainer.questions.reply', $question->id), [
                'body' => 'Resposta da diretora',
            ])
            ->assertRedirect();

        // A etiqueta deve refletir o papel real de quem respondeu — não o
        // "Formador" fixo antigo.
        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.formacao', $this->video->id))
            ->assertInertia(fn ($page) => $page
                ->where('qa.0.replies.0.author_role', 'Diretor da Academia')
            );
    }

    public function test_formando_nao_pode_responder_a_perguntas(): void
    {
        $question = AcademyVideoQuestion::create([
            'video_id' => $this->video->id,
            'user_id' => $this->otherTrainee->id,
            'body' => 'Pergunta',
        ]);

        // A rota de resposta está atrás do middleware de papéis de formador
        // (o RoleMiddleware da app redireciona não autorizados para a homepage).
        $this->actingAs($this->trainee)
            ->post(route('academy.trainer.questions.reply', $question->id), [
                'body' => 'Tentativa de resposta',
            ])
            ->assertRedirect(route('homepage'));

        $this->assertDatabaseMissing('academy_video_questions', ['parent_id' => $question->id]);
    }

    // ----------------------------------------------------------- observações

    public function test_observacoes_sao_privadas_do_autor(): void
    {
        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.formacao.note', $this->video->id), [
                'body' => 'A minha nota secreta',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('academy_video_notes', [
            'video_id' => $this->video->id,
            'user_id' => $this->trainee->id,
            'body' => 'A minha nota secreta',
        ]);

        // O próprio vê a nota…
        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.formacao', $this->video->id))
            ->assertInertia(fn ($page) => $page->where('note', 'A minha nota secreta'));

        // …outro formando não vê nada (nem a nota alheia).
        $this->actingAs($this->otherTrainee)
            ->get(route('academy.trainee.formacao', $this->video->id))
            ->assertInertia(fn ($page) => $page->where('note', null));
    }

    public function test_observacao_e_upsert_e_vazio_apaga(): void
    {
        $this->actingAs($this->trainee)->post(route('academy.trainee.formacao.note', $this->video->id), ['body' => 'v1']);
        $this->actingAs($this->trainee)->post(route('academy.trainee.formacao.note', $this->video->id), ['body' => 'v2']);

        $this->assertSame(1, AcademyVideoNote::where('user_id', $this->trainee->id)->count());
        $this->assertSame('v2', AcademyVideoNote::where('user_id', $this->trainee->id)->value('body'));

        $this->actingAs($this->trainee)->post(route('academy.trainee.formacao.note', $this->video->id), ['body' => '']);
        $this->assertSame(0, AcademyVideoNote::where('user_id', $this->trainee->id)->count());
    }

    // -------------------------------------------------------------- feedback

    public function test_feedback_e_upsert_com_rating_valido(): void
    {
        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.formacao.feedback', $this->video->id), [
                'rating' => 4,
                'comment' => 'Muito bom',
            ])
            ->assertRedirect();

        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.formacao.feedback', $this->video->id), [
                'rating' => 5,
            ]);

        $this->assertSame(1, AcademyVideoFeedback::where('user_id', $this->trainee->id)->count());
        $this->assertSame(5, AcademyVideoFeedback::where('user_id', $this->trainee->id)->first()->rating);

        // Rating fora de 1-5 é rejeitado.
        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.formacao.feedback', $this->video->id), ['rating' => 9])
            ->assertSessionHasErrors('rating');
    }

    // ------------------------------------------------------------- progresso

    public function test_progresso_combina_videos_e_testes(): void
    {
        // 2 vídeos no módulo, 1 concluído → componente de vídeos = 50%.
        $video2 = $this->makeVideo($this->module, 'Vídeo 2', 2);
        AcademyVideoProgress::create([
            'user_id' => $this->trainee->id,
            'video_id' => $this->video->id,
            'reached_end' => true,
            'completed_at' => now(),
        ]);

        // Quiz avaliado com 80% (melhor tentativa) → componente de testes = 80%.
        $quiz = AcademyQuiz::create([
            'module_id' => $this->module->id,
            'titulo' => 'Teste 1',
            'pontuacao_maxima' => 100,
            'is_active' => true,
        ]);
        $traineeRecord = AcademyTrainee::where('user_id', $this->trainee->id)->first();
        AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $traineeRecord->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'score' => 60,
            'status' => 'graded',
        ]);
        AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $traineeRecord->id,
            'started_at' => now()->subMinutes(30),
            'completed_at' => now(),
            'score' => 80,
            'status' => 'graded',
        ]);

        // % do módulo = média das componentes = (50 + 80) / 2 = 65.
        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.progress'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Academy/Trainee/Progress')
                ->where('modules.0.video_pct', 50)
                ->where('modules.0.quiz_pct', 80)
                ->where('modules.0.pct', 65)
                ->where('formacao.overall_pct', 65)
                ->has('attempts', 2)
            );
    }

    public function test_tentativa_avaliada_sem_nota_nao_conta_como_zero(): void
    {
        // 1 vídeo no módulo, concluído → componente de vídeos = 100%.
        AcademyVideoProgress::create([
            'user_id' => $this->trainee->id,
            'video_id' => $this->video->id,
            'reached_end' => true,
            'completed_at' => now(),
        ]);

        $quiz = AcademyQuiz::create([
            'module_id' => $this->module->id,
            'titulo' => 'Teste 1',
            'pontuacao_maxima' => 100,
            'is_active' => true,
        ]);
        $traineeRecord = AcademyTrainee::where('user_id', $this->trainee->id)->first();

        // Tentativa marcada como avaliada mas ainda sem nota atribuída — não
        // deve arrastar o quiz_pct para 0; deve ser tratada como ausente.
        AcademyQuizAttempt::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $traineeRecord->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'score' => null,
            'status' => 'graded',
        ]);

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.progress'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('modules.0.video_pct', 100)
                ->where('modules.0.quiz_pct', null)
                ->where('modules.0.quizzes_avaliados', 0)
                ->where('modules.0.pct', 100)
            );
    }

    public function test_progresso_so_com_videos(): void
    {
        AcademyVideoProgress::create([
            'user_id' => $this->trainee->id,
            'video_id' => $this->video->id,
            'reached_end' => true,
            'completed_at' => now(),
        ]);

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.progress'))
            ->assertInertia(fn ($page) => $page
                ->where('modules.0.video_pct', 100)
                ->where('modules.0.quiz_pct', null)
                ->where('modules.0.pct', 100)
                ->where('modules.0.is_completed', true)
                ->where('formacao.overall_pct', 100)
            );
    }
}
