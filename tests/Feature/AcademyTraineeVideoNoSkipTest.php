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
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-271 — Academia "video-first": secções + no-skip validado no servidor.
 *
 * Cobre o comportamento funcional (secções, gating sequencial, gate do teste) E
 * — o ponto crítico desta feature — que os BYPASS do lado do servidor estão
 * fechados:
 *
 *  - a duração é AUTORITATIVA (vídeo), nunca a do pedido → uma `duration`
 *    minúscula forjada não conclui o vídeo (nem sequer é fixada se implausível);
 *  - o avanço por reporte está limitado pelo TEMPO REAL decorrido → o "walk" de
 *    +Ns em loop não percorre uma hora de vídeo em segundos;
 *  - o flag reached_end do cliente é ignorado;
 *  - progresso/conclusão num módulo fora do currículo (outro tipo / arquivado)
 *    é rejeitado;
 *  - o fluxo honesto (duração real + tempo real) conclui na mesma.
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

    private function makeModule(string $tipo = 'consultor', bool $active = true): AcademyModule
    {
        return AcademyModule::create([
            'nome' => 'Formação de Consultor',
            'tipo' => $tipo,
            'ordem' => 0,
            'is_active' => $active,
        ]);
    }

    /**
     * @param float|null $duration Duração autoritativa (staff). null = sem
     *                             duração definida (exercita o fallback de
     *                             "fixar no primeiro reporte").
     */
    private function makeVideo(AcademyModule $module, ?AcademyModuleSection $section, int $ordem, string $titulo, ?float $duration = 10.0): AcademyModuleVideo
    {
        return AcademyModuleVideo::create([
            'module_id' => $module->id,
            'section_id' => $section?->id,
            'titulo' => $titulo,
            'path' => "academy/module-videos/{$titulo}.mp4",
            'mime_type' => 'video/mp4',
            'ordem' => $ordem,
            'duration' => $duration,
        ]);
    }

    private function progress(AcademyModuleVideo $video, array $payload)
    {
        return $this->actingAs($this->trainee)
            ->postJson(route('academy.trainee.modules.video-progress', $video->id), $payload);
    }

    /**
     * Vê um vídeo HONESTAMENTE até ao fim — duração autoritativa (do vídeo) e
     * tempo real decorrido (travel) — e marca-o concluído. Estabelece a linha de
     * progresso perto do início, deixa passar tempo real suficiente e só então
     * reporta a posição final (o teto de tempo real permite-o).
     */
    private function watchAndComplete(AcademyModuleVideo $video): void
    {
        $duration = $video->duration ?? 10.0;

        $this->progress($video, ['position' => 0, 'duration' => $duration])->assertOk();

        $this->travel((int) ceil($duration) + 5)->seconds();

        $this->progress($video, ['position' => $duration, 'duration' => $duration])
            ->assertOk()
            ->assertJsonPath('reached_end', true);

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
            ->get(route('academy.trainee.formacao'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Academy/Trainee/Formacao')
                ->where('modules.0.sections.0.titulo', 'Secção A')
                ->where('modules.0.sections.1.titulo', 'Secção B')
                ->where('modules.0.sections.0.videos.0.titulo', 'A1')
                ->where('modules.0.total_videos', 2)
            );
    }

    public function test_server_rejects_forward_progress_jump(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', 100.0);

        // Salto para a frente (posição 90 com furthest 0) → rejeitado (422).
        $this->progress($video, ['position' => 90, 'duration' => 100])->assertStatus(422);

        // Não persistiu qualquer avanço.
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
        $video = $this->makeVideo($module, null, 0, 'V1', 10.0);

        // Avanço dentro da tolerância, mas ainda longe do fim.
        $this->progress($video, ['position' => 5, 'duration' => 10])
            ->assertOk()->assertJsonPath('reached_end', false);

        // Chega ao fim (>= 0.98 * duração) → reached_end decidido no servidor.
        $this->progress($video, ['position' => 10, 'duration' => 10])
            ->assertOk()->assertJsonPath('reached_end', true);
    }

    public function test_complete_is_rejected_before_video_is_watched_through(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', 10.0);

        // Só viu metade → não pode concluir (validado no servidor).
        $this->progress($video, ['position' => 5, 'duration' => 10])->assertOk();

        $this->actingAs($this->trainee)
            ->from(route('academy.trainee.formacao'))
            ->post(route('academy.trainee.modules.video-complete', $video->id))
            ->assertSessionHasErrors('video');

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertNotNull($p);
        $this->assertNull($p->completed_at);
        $this->assertFalse((bool) $p->reached_end);
    }

    // ---------------------------------------------------------------------
    // BLOCKER 1 — a duração é autoritativa (vídeo), NUNCA a do pedido.
    // ---------------------------------------------------------------------

    public function test_crafted_tiny_duration_does_not_complete_when_staff_duration_is_set(): void
    {
        $module = $this->makeModule();
        // Duração real 1h definida pelo staff.
        $video = $this->makeVideo($module, null, 0, 'V1', 3600.0);

        // O exploit original: um único POST {position:0/1, duration:1} concluía
        // qualquer vídeo. Agora a duração do pedido é ignorada.
        $this->progress($video, ['position' => 1, 'duration' => 1])
            ->assertOk()
            ->assertJsonPath('reached_end', false);

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertFalse((bool) $p->reached_end);

        // E não é possível concluir.
        $this->actingAs($this->trainee)
            ->from(route('academy.trainee.formacao'))
            ->post(route('academy.trainee.modules.video-complete', $video->id))
            ->assertSessionHasErrors('video');

        // A duração autoritativa do vídeo não foi adulterada pelo pedido.
        $video->refresh();
        $this->assertEqualsWithDelta(3600.0, (float) $video->duration, 0.01);
    }

    public function test_implausibly_small_duration_is_not_pinned_and_does_not_complete(): void
    {
        $module = $this->makeModule();
        // Sem duração do staff → cai no fallback de "fixar no primeiro reporte".
        $video = $this->makeVideo($module, null, 0, 'V1', null);

        // Uma duração forjada minúscula (1s) NÃO é plausível → não é fixada.
        $this->progress($video, ['position' => 0.5, 'duration' => 1])
            ->assertOk()
            ->assertJsonPath('reached_end', false);

        $video->refresh();
        $this->assertNull($video->duration, 'Duração implausível não deve ser fixada.');

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertFalse((bool) $p->reached_end);

        $this->actingAs($this->trainee)
            ->from(route('academy.trainee.formacao'))
            ->post(route('academy.trainee.modules.video-complete', $video->id))
            ->assertSessionHasErrors('video');
    }

    public function test_pins_first_plausible_duration_then_treats_it_as_authoritative(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', null);

        // Primeiro reporte plausível fixa a duração autoritativa.
        $this->progress($video, ['position' => 3, 'duration' => 60])->assertOk();
        $video->refresh();
        $this->assertEqualsWithDelta(60.0, (float) $video->duration, 0.01);

        // Um reporte posterior com duração forjada NÃO altera a autoritativa.
        $this->travel(70)->seconds();
        $this->progress($video, ['position' => 3, 'duration' => 2])->assertOk();
        $video->refresh();
        $this->assertEqualsWithDelta(60.0, (float) $video->duration, 0.01);
    }

    public function test_client_reached_end_flag_is_ignored(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', 100.0);

        // O cliente tenta impingir reached_end/completed — devem ser ignorados.
        $this->progress($video, [
            'position' => 1,
            'duration' => 1,
            'reached_end' => true,
            'completed' => true,
        ])->assertOk()->assertJsonPath('reached_end', false);

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertFalse((bool) $p->reached_end);
        $this->assertNull($p->completed_at);
    }

    // ---------------------------------------------------------------------
    // BLOCKER 2 — avanço limitado pelo tempo real decorrido (+ throttle).
    // ---------------------------------------------------------------------

    public function test_forward_progress_is_capped_by_wall_clock_elapsed_time(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', 3600.0);

        // Estabelece a linha perto do início.
        $this->progress($video, ['position' => 2, 'duration' => 3600])->assertOk();

        // Sem tempo real decorrido, o "walk" para 600s é rejeitado: não há tempo
        // real que o justifique (defeitos o playbackRate=16 e o loop de +Ns).
        $this->progress($video, ['position' => 600, 'duration' => 3600])->assertStatus(422);

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertLessThan(600.0, (float) $p->furthest_position);
        $this->assertFalse((bool) $p->reached_end);

        // Passa 700s reais → o mesmo avanço passa a ser permitido. Percorrer o
        // vídeo custa tempo real.
        $this->travel(700)->seconds();
        $this->progress($video, ['position' => 600, 'duration' => 3600])->assertOk();
    }

    public function test_progress_endpoint_is_rate_limited(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', 3600.0);

        // Defesa em profundidade: um loop de reportes bate no throttle (40/min).
        $got429 = false;
        for ($i = 0; $i < 45; $i++) {
            $status = $this->progress($video, ['position' => min($i * 4, 3000), 'duration' => 3600])->status();
            if ($status === 429) {
                $got429 = true;
                break;
            }
        }

        $this->assertTrue($got429, 'O endpoint de progresso deve ser rate-limited (throttle).');
    }

    // ---------------------------------------------------------------------
    // MED-5 — progresso/conclusão só em módulos do currículo ativo.
    // ---------------------------------------------------------------------

    public function test_progress_and_complete_rejected_outside_active_curriculum(): void
    {
        // Módulo de OUTRO tipo (o formando é Consultor).
        $other = $this->makeModule('diretor_equipa', true);
        $vOther = $this->makeVideo($other, null, 0, 'X1', 10.0);
        $this->progress($vOther, ['position' => 1, 'duration' => 10])->assertStatus(403);

        // Módulo do tipo certo mas ARQUIVADO (inativo).
        $inactive = $this->makeModule('consultor', false);
        $vInactive = $this->makeVideo($inactive, null, 0, 'Y1', 10.0);
        $this->progress($vInactive, ['position' => 1, 'duration' => 10])->assertStatus(403);

        // complete() também é rejeitado.
        $this->actingAs($this->trainee)
            ->from(route('academy.trainee.formacao'))
            ->post(route('academy.trainee.modules.video-complete', $vInactive->id))
            ->assertSessionHasErrors('video');
    }

    // ---------------------------------------------------------------------
    // MED-4 — reset das conclusões forjadas pelo antigo endpoint /visto.
    // ---------------------------------------------------------------------

    public function test_legacy_client_trusted_completions_are_reset_by_migration(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', 10.0);

        // Linha "legado": escrita pelo antigo endpoint /visto, que confiava no
        // cliente (reached_end/completed sem validação; sem furthest/duration).
        DB::table('academy_video_progress')->insert([
            'user_id' => $this->trainee->id,
            'video_id' => $video->id,
            'furthest_position' => 0,
            'duration' => null,
            'reached_end' => true,
            'completed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Re-corre a migração no-skip → reset das vitórias forjadas (idempotente:
        // as colunas já existem, só o reset é aplicado).
        $migration = include database_path('migrations/2026_08_23_000030_add_furthest_position_to_academy_video_progress_table.php');
        $migration->up();

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertFalse((bool) $p->reached_end);
        $this->assertNull($p->completed_at);
        $this->assertSame(0.0, (float) $p->furthest_position);
    }

    // ---------------------------------------------------------------------
    // Fluxo honesto e gating sequencial.
    // ---------------------------------------------------------------------

    public function test_honest_flow_with_real_duration_and_elapsed_completes(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', 30.0);

        $this->progress($video, ['position' => 0, 'duration' => 30])->assertOk();

        // Tempo real suficiente decorre → reporta a posição final.
        $this->travel(35)->seconds();
        $this->progress($video, ['position' => 30, 'duration' => 30])
            ->assertOk()
            ->assertJsonPath('reached_end', true);

        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.modules.video-complete', $video->id))
            ->assertSessionHasNoErrors();

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertNotNull($p->completed_at);
    }

    public function test_next_video_is_locked_until_previous_is_completed(): void
    {
        $module = $this->makeModule();
        $v1 = $this->makeVideo($module, null, 0, 'V1', 10.0);
        $v2 = $this->makeVideo($module, null, 1, 'V2', 10.0);

        // Estado inicial: V1 desbloqueado, V2 bloqueado.
        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.formacao'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('modules.0.sections.0.videos.0.unlocked', true)
                ->where('modules.0.sections.0.videos.1.unlocked', false)
                ->where('modules.0.test_unlocked', false)
            );

        // Server-side gate: não é possível registar progresso num vídeo bloqueado.
        $this->progress($v2, ['position' => 1, 'duration' => 5])->assertStatus(403);

        // Concluir V1 desbloqueia V2.
        $this->watchAndComplete($v1);

        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.formacao'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('modules.0.sections.0.videos.1.unlocked', true)
            );

        // Agora já aceita progresso em V2.
        $this->progress($v2, ['position' => 1, 'duration' => 10])->assertOk();
    }

    public function test_module_test_is_locked_until_all_videos_completed(): void
    {
        $module = $this->makeModule();
        $v1 = $this->makeVideo($module, null, 0, 'V1', 10.0);
        $v2 = $this->makeVideo($module, null, 1, 'V2', 10.0);

        $quiz = AcademyQuiz::create([
            'module_id' => $module->id,
            'titulo' => 'Teste do Módulo',
            'pontuacao_maxima' => 100,
            'is_active' => true,
        ]);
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
            ->get(route('academy.trainee.formacao'))
            ->assertInertia(fn (Assert $page) => $page->where('modules.0.test_unlocked', true));

        // start() deixa de bloquear: redireciona para a página de resposta.
        $response = $this->actingAs($this->trainee)
            ->post(route('academy.trainee.quizzes.start', $quiz->id));
        $response->assertRedirect();
        $this->assertStringNotContainsString('meus-quizzes', $response->headers->get('Location'));
        $this->assertDatabaseCount('academy_quiz_attempts', 1);
    }
}
