<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyModule;
use App\Models\AcademyModuleSection;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyQuiz;
use App\Models\AcademyQuizAssignment;
use App\Models\AcademyTrainee;
use App\Models\AcademyVideoProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-271 — Academia "video-first": secções + no-skip validado no servidor.
 *
 * Cobre: secções renderizadas por ordem; salto de progresso rejeitado no
 * servidor; conclusão bloqueada antes de o vídeo ser visto até ao fim;
 * desbloqueio sequencial do próximo vídeo; teste do módulo bloqueado até todos
 * os vídeos estarem concluídos (gate não contornável pela UI).
 */
class AcademyTraineeVideoNoSkipTest extends TestCase
{
    use RefreshDatabase;

    private User $trainee;
    private AcademyTrainee $traineeRecord;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Trainee', 'web');
        $this->trainee = User::factory()->create();
        $this->trainee->assignRole('Trainee');

        $candidate = AcademyCandidate::create([
            'nome_completo' => 'Joaquim Formando',
            'email' => $this->trainee->email,
            'contacto' => '910000000',
            'cargo_pretendido' => 'Consultor',
        ]);

        $this->traineeRecord = AcademyTrainee::create([
            'candidate_id' => $candidate->id,
            'user_id' => $this->trainee->id,
            'registration_date' => now()->toDateString(),
            'status' => 'in_training',
        ]);
    }

    private function makeModule(): AcademyModule
    {
        return AcademyModule::create([
            'nome' => 'Formação de Consultor',
            'tipo' => 'consultor',
            'ordem' => 0,
            'is_active' => true,
        ]);
    }

    private function makeVideo(AcademyModule $module, ?AcademyModuleSection $section, int $ordem, string $titulo): AcademyModuleVideo
    {
        return AcademyModuleVideo::create([
            'module_id' => $module->id,
            'section_id' => $section?->id,
            'titulo' => $titulo,
            'path' => "academy/module-videos/{$titulo}.mp4",
            'mime_type' => 'video/mp4',
            'ordem' => $ordem,
        ]);
    }

    /** Vê um vídeo até ao fim (progresso linear válido) e marca-o concluído. */
    private function watchAndComplete(AcademyModuleVideo $video, float $duration = 5.0): void
    {
        $this->actingAs($this->trainee)
            ->postJson(route('academy.trainee.modules.video-progress', $video->id), [
                'position' => $duration,
                'duration' => $duration,
            ])->assertOk();

        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.modules.video-complete', $video->id))
            ->assertSessionHasNoErrors();
    }

    public function test_sections_render_in_order_with_their_videos(): void
    {
        $module = $this->makeModule();
        // Criadas fora de ordem de propósito; devem sair ordenadas por `ordem`.
        $secB = AcademyModuleSection::create(['module_id' => $module->id, 'titulo' => 'Secção B', 'ordem' => 1]);
        $secA = AcademyModuleSection::create(['module_id' => $module->id, 'titulo' => 'Secção A', 'ordem' => 0]);
        $this->makeVideo($module, $secA, 0, 'A1');
        $this->makeVideo($module, $secB, 0, 'B1');

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.modules'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Academy/Trainee/Modules')
                ->where('modules.0.sections.0.titulo', 'Secção A')
                ->where('modules.0.sections.1.titulo', 'Secção B')
                ->where('modules.0.sections.0.videos.0.titulo', 'A1')
                ->where('modules.0.total_videos', 2)
            );
    }

    public function test_server_rejects_forward_progress_jump(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1');

        // Salto para a frente (posição 90 com furthest 0) → rejeitado (422).
        $this->actingAs($this->trainee)
            ->postJson(route('academy.trainee.modules.video-progress', $video->id), [
                'position' => 90,
                'duration' => 100,
            ])
            ->assertStatus(422);

        // Não persistiu qualquer avanço (nenhuma linha com furthest > 0 nem
        // reached_end = true para este vídeo/formando).
        $p = AcademyVideoProgress::where('user_id', $this->trainee->id)
            ->where('video_id', $video->id)
            ->first();
        if ($p !== null) {
            $this->assertSame(0.0, (float) $p->furthest_position);
            $this->assertFalse((bool) $p->reached_end);
        } else {
            $this->assertTrue(true);
        }
    }

    public function test_linear_progress_advances_and_sets_reached_end_on_server(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1');

        // Avanço dentro da tolerância, mas ainda longe do fim.
        $this->actingAs($this->trainee)
            ->postJson(route('academy.trainee.modules.video-progress', $video->id), [
                'position' => 5, 'duration' => 10,
            ])->assertOk()->assertJsonPath('reached_end', false);

        // Chega ao fim (10 >= 10 - epsilon) → reached_end decidido no servidor.
        $this->actingAs($this->trainee)
            ->postJson(route('academy.trainee.modules.video-progress', $video->id), [
                'position' => 10, 'duration' => 10,
            ])->assertOk()->assertJsonPath('reached_end', true);
    }

    public function test_complete_is_rejected_before_video_is_watched_through(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1');

        // Só viu metade → não pode concluir (validado no servidor).
        $this->actingAs($this->trainee)
            ->postJson(route('academy.trainee.modules.video-progress', $video->id), [
                'position' => 5, 'duration' => 100,
            ])->assertOk();

        $this->actingAs($this->trainee)
            ->from(route('academy.trainee.modules'))
            ->post(route('academy.trainee.modules.video-complete', $video->id))
            ->assertSessionHasErrors('video');

        // Existe progresso (viu metade) mas NÃO foi concluído.
        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertNotNull($p);
        $this->assertNull($p->completed_at);
        $this->assertFalse((bool) $p->reached_end);
    }

    public function test_next_video_is_locked_until_previous_is_completed(): void
    {
        $module = $this->makeModule();
        $v1 = $this->makeVideo($module, null, 0, 'V1');
        $v2 = $this->makeVideo($module, null, 1, 'V2');

        // Estado inicial: V1 desbloqueado, V2 bloqueado.
        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.modules'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('modules.0.sections.0.videos.0.unlocked', true)
                ->where('modules.0.sections.0.videos.1.unlocked', false)
                ->where('modules.0.test_unlocked', false)
            );

        // Server-side gate: não é possível registar progresso num vídeo bloqueado.
        $this->actingAs($this->trainee)
            ->postJson(route('academy.trainee.modules.video-progress', $v2->id), [
                'position' => 1, 'duration' => 5,
            ])->assertStatus(403);

        // Concluir V1 desbloqueia V2 (e mais tarde o teste).
        $this->watchAndComplete($v1);

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.modules'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('modules.0.sections.0.videos.1.unlocked', true)
            );

        // Agora já aceita progresso em V2.
        $this->actingAs($this->trainee)
            ->postJson(route('academy.trainee.modules.video-progress', $v2->id), [
                'position' => 1, 'duration' => 5,
            ])->assertOk();
    }

    public function test_module_test_is_locked_until_all_videos_completed(): void
    {
        Role::findOrCreate('Trainee', 'web');

        $module = $this->makeModule();
        $v1 = $this->makeVideo($module, null, 0, 'V1');
        $v2 = $this->makeVideo($module, null, 1, 'V2');

        $quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste do Módulo',
            'pontuacao_maxima' => 100,
            'is_active' => true,
        ]);
        // Atribuição direta ao formando (integra com o fluxo do #210).
        AcademyQuizAssignment::create([
            'quiz_id' => $quiz->id,
            'trainee_id' => $this->traineeRecord->id,
            'assigned_by' => $this->trainee->id,
        ]);

        // Vídeos por concluir → iniciar o teste é bloqueado no servidor.
        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.quizzes.start', $quiz->id))
            ->assertRedirect(route('academy.trainee.quizzes'))
            ->assertSessionHas('error');

        $this->assertDatabaseCount('academy_quiz_attempts', 0);

        // Concluir todos os vídeos → o teste desbloqueia.
        $this->watchAndComplete($v1);
        $this->watchAndComplete($v2);

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.modules'))
            ->assertInertia(fn (Assert $page) => $page->where('modules.0.test_unlocked', true));

        // start() deixa de bloquear: redireciona para a página de resposta.
        $response = $this->actingAs($this->trainee)
            ->post(route('academy.trainee.quizzes.start', $quiz->id));
        $response->assertRedirect();
        $this->assertStringNotContainsString('meus-quizzes', $response->headers->get('Location'));
        $this->assertDatabaseCount('academy_quiz_attempts', 1);
    }
}
