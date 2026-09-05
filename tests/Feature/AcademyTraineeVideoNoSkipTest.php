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
use Illuminate\Support\Facades\Storage;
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
 *  - a duração é AUTORITATIVA (staff, ou lida do próprio ficheiro), NUNCA a do
 *    pedido → nenhuma `duration` forjada conclui o vídeo nem fica gravada nele;
 *  - sem duração do servidor o vídeo não pode ser concluído de todo (falha
 *    FECHADA) — não se acredita no cliente por falta de alternativa;
 *  - o avanço está limitado pelo ORÇAMENTO CUMULATIVO de tempo real → nem o
 *    "walk" de +Ns em loop nem o playbackRate elevado percorrem uma hora de
 *    vídeo em segundos;
 *  - o flag reached_end do cliente é ignorado;
 *  - o gate de desbloqueio é CUMULATIVO e aplica-se a progresso, conclusão e
 *    também a Q&A / observações / feedback;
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
     * @param float|null $duration Duração autoritativa (staff). null = vídeo sem
     *                             duração no servidor; como o `path` não existe
     *                             em disco, também não há nada para ler dele —
     *                             é o cenário de falha FECHADA.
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

        // Avanço dentro da folga, mas ainda longe do fim.
        $this->progress($video, ['position' => 5, 'duration' => 10])
            ->assertOk()->assertJsonPath('reached_end', false);

        // Chegar ao fim exige tempo real: o orçamento cumulativo só cresce com
        // segundos realmente decorridos.
        $this->travel(6)->seconds();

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
        // Sem duração do staff (e sem ficheiro em disco de onde a ler).
        $video = $this->makeVideo($module, null, 0, 'V1', null);

        // Uma duração forjada minúscula (1s) não é aceite como autoritativa.
        $this->progress($video, ['position' => 0.5, 'duration' => 1])
            ->assertOk()
            ->assertJsonPath('reached_end', false);

        $video->refresh();
        $this->assertNull($video->duration, 'A duração do pedido nunca pode ficar gravada no vídeo.');

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertFalse((bool) $p->reached_end);

        $this->actingAs($this->trainee)
            ->from(route('academy.trainee.formacao'))
            ->post(route('academy.trainee.modules.video-complete', $video->id))
            ->assertSessionHasErrors('video');
    }

    /**
     * REGRESSÃO (HIGH, herdada do #219): um único pedido forjado concluía
     * QUALQUER vídeo sem duração definida pelo staff — e envenenava-o para todos.
     *
     * O buraco: MIN_PINNABLE_DURATION (5.0) estava ABAIXO da folga de avanço
     * (8.0). Numa linha de progresso nova o teto era 0 + 8, por isso um POST
     * {position: 5, duration: 5} passava a validação de salto, fixava 5.0 como
     * duração AUTORITATIVA do vídeo e satisfazia logo `furthest >= 0.98 * 5`.
     * Toda a banda [5, 8.16] era concluível num só pedido, e como
     * authoritativeDuration() devolvia a duração fixada para sempre, o valor
     * envenenado passava a valer para TODOS os formandos.
     *
     * Hoje a duração do pedido é ignorada: só o staff (ou o próprio ficheiro) a
     * define.
     */
    public function test_forged_duration_inside_tolerance_band_cannot_complete_a_video(): void
    {
        // A banda exata do exploit [posição, duração forjada]: duração >= antigo
        // MIN_PINNABLE (5.0) e <= folga/0.98 (8.16), com a posição dentro da
        // folga de avanço (<= 8.0) para o pedido ser aceite.
        foreach ([[5.0, 5.0], [6.0, 6.0], [8.0, 8.0], [8.0, 8.16]] as [$position, $forged]) {
            $module = $this->makeModule();
            $video = $this->makeVideo($module, null, 0, "V{$position}-{$forged}", null);

            $this->progress($video, ['position' => $position, 'duration' => $forged])
                ->assertOk()
                ->assertJsonPath('reached_end', false);

            $video->refresh();
            $this->assertNull(
                $video->duration,
                "Uma duração forjada de {$forged}s não pode tornar-se a duração autoritativa do vídeo."
            );

            $this->actingAs($this->trainee)
                ->from(route('academy.trainee.formacao'))
                ->post(route('academy.trainee.modules.video-complete', $video->id))
                ->assertSessionHasErrors('video');

            $p = AcademyVideoProgress::where('video_id', $video->id)->first();
            $this->assertFalse((bool) $p->reached_end);
            $this->assertNull($p->completed_at);
        }
    }

    /**
     * REGRESSÃO (HIGH): a duração envenenada por um formando aplicava-se a
     * TODOS. Aqui o segundo formando tem de encontrar o vídeo exatamente como
     * estava — sem duração e por concluir.
     */
    public function test_forged_duration_does_not_leak_to_other_trainees(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', null);

        $this->progress($video, ['position' => 5, 'duration' => 5])->assertOk();

        $other = User::factory()->create();
        $other->assignRole('Trainee');
        $otherCandidate = AcademyCandidate::create([
            'nome_completo' => 'Outra Formanda',
            'email' => $other->email,
            'contacto' => '910000001',
            'cargo_pretendido' => 'Consultor',
        ]);
        AcademyTrainee::create([
            'candidate_id' => $otherCandidate->id,
            'user_id' => $other->id,
            'registration_date' => now()->toDateString(),
            'status' => 'in_training',
        ]);

        $video->refresh();
        $this->assertNull($video->duration);

        $this->actingAs($other)
            ->postJson(route('academy.trainee.modules.video-progress', $video->id), ['position' => 1, 'duration' => 5])
            ->assertOk()
            ->assertJsonPath('reached_end', false);

        $this->actingAs($other)
            ->from(route('academy.trainee.formacao'))
            ->post(route('academy.trainee.modules.video-complete', $video->id))
            ->assertSessionHasErrors('video');
    }

    /**
     * REGRESSÃO (HIGH) — falha FECHADA: sem duração vinda do servidor, nem
     * sequer ver o vídeo "honestamente" (com tempo real a passar) o conclui. É a
     * diferença entre não saber e acreditar no cliente.
     */
    public function test_video_without_server_side_duration_can_never_be_completed(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', null);

        // Percurso honesto: 8 heartbeats de 4s, com 4s reais entre cada um.
        for ($i = 1; $i <= 8; $i++) {
            $this->travel(4)->seconds();
            $this->progress($video, ['position' => $i * 4, 'duration' => 30])
                ->assertOk()
                ->assertJsonPath('reached_end', false);
        }

        $video->refresh();
        $this->assertNull($video->duration);

        $this->actingAs($this->trainee)
            ->from(route('academy.trainee.formacao'))
            ->post(route('academy.trainee.modules.video-complete', $video->id))
            ->assertSessionHasErrors('video');

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertNull($p->completed_at);
    }

    /**
     * Rede de segurança para os vídeos antigos (a migração que criou a coluna
     * `duration` é aditiva e não tem backfill): quando o staff ainda não definiu
     * a duração, o servidor lê-a do PRÓPRIO ficheiro. Continua a ser o servidor a
     * decidir — repare-se que o pedido envia uma duração forjada de 5s e o vídeo
     * fica com os 90s reais do ficheiro.
     */
    public function test_missing_duration_is_recovered_from_the_video_file_not_from_the_request(): void
    {
        // Ficheiro APENAS no disco público — o caso dos vídeos ainda não movidos
        // pela migração de LF-100090. O fallback tem de continuar a encontrá-lo.
        Storage::fake('public');
        Storage::fake('private');

        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', null);

        Storage::disk('public')->put($video->path, $this->fakeMp4(90.0));

        $this->progress($video, ['position' => 1, 'duration' => 5])
            ->assertOk()
            ->assertJsonPath('reached_end', false);

        $video->refresh();
        $this->assertEqualsWithDelta(90.0, (float) $video->duration, 0.01);
    }

    /**
     * A MESMA rede de segurança, com o ficheiro no disco PRIVADO.
     *
     * LF-100090 move os vídeos dos módulos de `public` para `private`. A leitura
     * da duração autoritativa não pode ficar presa a um disco fixo: se ficasse,
     * deixaria de encontrar o ficheiro em silêncio — sem erro nem log — e como a
     * leitura é fail-closed por desenho, TODOS os vídeos sem `duration` definida
     * pelo staff passariam a ser impossíveis de concluir pelo formando.
     *
     * Este teste FALHA se `authoritativeDuration()` voltar a fixar `public`.
     */
    public function test_missing_duration_is_recovered_when_the_file_lives_on_the_private_disk(): void
    {
        Storage::fake('public');
        Storage::fake('private');

        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', null);

        // Só no disco privado — o público está explicitamente vazio.
        Storage::disk('private')->put($video->path, $this->fakeMp4(90.0));
        Storage::disk('public')->assertMissing($video->path);

        $this->progress($video, ['position' => 1, 'duration' => 5])
            ->assertOk()
            ->assertJsonPath('reached_end', false);

        $video->refresh();
        $this->assertEqualsWithDelta(90.0, (float) $video->duration, 0.01);
    }

    /**
     * O que realmente interessa ao formando: um vídeo SEM `duration` gravada
     * (legado, ou carregado por `update()` onde a duração é nullable) continua a
     * poder ser CONCLUÍDO quando o ficheiro está no disco privado.
     *
     * Sem a resolução dinâmica do disco isto ficava preso para sempre: duração
     * null → reached_end nunca → "Tens de ver o vídeo até ao fim". Sem erro
     * visível para ninguém.
     */
    public function test_video_without_stored_duration_is_completable_from_the_private_disk(): void
    {
        Storage::fake('public');
        Storage::fake('private');

        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', null);
        Storage::disk('private')->put($video->path, $this->fakeMp4(30.0));

        // Primeiro reporte: o servidor lê os 30s reais do ficheiro e fixa-os.
        $this->progress($video, ['position' => 0, 'duration' => 5])->assertOk();
        $video->refresh();
        $this->assertEqualsWithDelta(30.0, (float) $video->duration, 0.01);

        // Visionamento honesto: tempo real suficiente e só então a posição final.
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

    /**
     * O disco resolve-se pelo sítio onde o ficheiro ESTÁ, e o privado tem
     * precedência (mesmo critério de DocumentStorageService::diskFor).
     */
    public function test_video_disk_is_resolved_from_where_the_file_actually_is(): void
    {
        Storage::fake('public');
        Storage::fake('private');

        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', null);

        $this->assertNull($video->resolveDisk(), 'sem ficheiro não há disco');

        Storage::disk('public')->put($video->path, 'x');
        $this->assertSame('public', $video->resolveDisk());

        Storage::disk('private')->put($video->path, 'x');
        $this->assertSame('private', $video->resolveDisk(), 'privado tem precedência');
    }

    /**
     * mp4 mínimo (ftyp + moov/mvhd) com a duração pedida, em timescale 1000.
     */
    private function fakeMp4(float $seconds): string
    {
        $mvhd = pack('N', 108) . 'mvhd' . pack('N', 0) . pack('N', 0) . pack('N', 0)
            . pack('N', 1000) . pack('N', (int) round($seconds * 1000)) . str_repeat("\0", 80);

        return pack('N', 24) . 'ftyp' . 'isom' . pack('N', 512) . 'isomavc1'
            . pack('N', strlen($mvhd) + 8) . 'moov' . $mvhd;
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

        // Nem sequer 700s de espera destapam o salto: o crédito por reporte está
        // limitado (MAX_CREDIT_PER_REPORT), senão deixar a página aberta durante
        // a duração do vídeo dava direito a saltá-lo todo de uma vez.
        $this->travel(700)->seconds();
        $this->progress($video, ['position' => 600, 'duration' => 3600])->assertStatus(422);

        // Ver mesmo os 600s (heartbeats com tempo real a passar) chega lá.
        for ($i = 1; $i <= 12; $i++) {
            $this->travel(50)->seconds();
            $this->progress($video, ['position' => $i * 50, 'duration' => 3600])->assertOk();
        }

        $p->refresh();
        $this->assertGreaterThanOrEqual(600.0, (float) $p->furthest_position);
    }

    /**
     * REGRESSÃO (MEDIUM, herdada do #219): o teto de avanço era INCREMENTAL —
     * `furthest_position + (agora - updated_at) + folga` — pelo que cada reporte
     * aceite ganhava os 8s de folga OUTRA VEZ, mesmo sem passar tempo nenhum.
     * Medido no #219: 40 pedidos em 0s de relógio davam +316s de vídeo, ~5,3x
     * mais depressa do que ver (uma hora de vídeo em ~11 min com o throttle
     * 40/min). O comentário do código dizia que isto estava impedido; não estava.
     *
     * Hoje o teto é ABSOLUTO sobre o orçamento cumulativo de tempo real: N
     * pedidos sem tempo real a passar não passam da folga.
     */
    public function test_incremental_walk_cannot_outpace_real_time(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', 3600.0);

        // 35 reportes "a subir 8s de cada vez" (o walk do exploit), sem que
        // passe um único segundo de relógio. Abaixo do throttle de 40/min, para
        // isolar a mecânica do orçamento do rate limit.
        for ($i = 1; $i <= 35; $i++) {
            $this->progress($video, ['position' => $i * 8, 'duration' => 3600]);
        }

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertNotNull($p);
        $this->assertLessThanOrEqual(
            8.0,
            (float) $p->furthest_position,
            'Sem tempo real decorrido, nenhum número de reportes pode avançar para além da folga.'
        );
        $this->assertFalse((bool) $p->reached_end);

        // E mesmo com tempo real a passar, o avanço não pode ir MAIS DEPRESSA do
        // que ele: 10 reportes a 10s reais de intervalo, cada um a pedir 40s de
        // vídeo (4x a velocidade real), não passam dos 100s decorridos (+ folga).
        for ($i = 1; $i <= 10; $i++) {
            $this->travel(10)->seconds();
            $this->progress($video, ['position' => $i * 40, 'duration' => 3600]);
        }

        $p->refresh();
        $this->assertLessThanOrEqual(
            100.0 + 8.0,
            (float) $p->furthest_position,
            'O avanço aceite não pode ultrapassar o tempo real decorrido (+ folga).'
        );
    }

    /**
     * O contraponto honesto do teste anterior: o player real (heartbeats de 4s,
     * posição a acompanhar o relógio) tem de continuar a ser aceite de ponta a
     * ponta, incluindo o reached_end no fim.
     */
    public function test_honest_realtime_playback_is_accepted_end_to_end(): void
    {
        $module = $this->makeModule();
        $video = $this->makeVideo($module, null, 0, 'V1', 60.0);

        for ($i = 1; $i <= 15; $i++) {
            $this->travel(4)->seconds();
            $this->progress($video, ['position' => $i * 4, 'duration' => 60])->assertOk();
        }

        $p = AcademyVideoProgress::where('video_id', $video->id)->first();
        $this->assertTrue((bool) $p->reached_end);

        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.modules.video-complete', $video->id))
            ->assertSessionHasNoErrors();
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

    /**
     * REGRESSÃO (LOW, herdada do #219): o gate do lado da ESCRITA era mais fraco
     * do que o da leitura. buildModulePayload() calcula `unlocked` de forma
     * CUMULATIVA (todos os anteriores concluídos), mas videoUnlockedForUser() só
     * olhava para o vídeo IMEDIATAMENTE anterior — bastava ter o N-1 concluído
     * para escrever progresso no N com buracos atrás.
     */
    public function test_write_side_unlock_gate_is_cumulative_like_the_read_side(): void
    {
        $module = $this->makeModule();
        $v1 = $this->makeVideo($module, null, 0, 'V1', 10.0);
        $v2 = $this->makeVideo($module, null, 1, 'V2', 10.0);
        $v3 = $this->makeVideo($module, null, 2, 'V3', 10.0);

        // Buraco: V2 consta como concluído mas V1 não (linha antiga/forjada).
        AcademyVideoProgress::create([
            'user_id' => $this->trainee->id,
            'video_id' => $v2->id,
            'reached_end' => true,
            'completed_at' => now(),
        ]);

        // A página já mostrava V3 bloqueado; o servidor tem de dizer o mesmo.
        $this->actingAs($this->trainee)
            ->get(route('academy.trainee.formacao'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('modules.0.sections.0.videos.2.unlocked', false)
            );

        $this->progress($v3, ['position' => 1, 'duration' => 10])->assertStatus(403);

        $this->actingAs($this->trainee)
            ->from(route('academy.trainee.formacao'))
            ->post(route('academy.trainee.modules.video-complete', $v3->id))
            ->assertSessionHasErrors('video');

        // Fechado o buraco (V1 concluído), V3 desbloqueia.
        $this->watchAndComplete($v1);
        $this->progress($v3, ['position' => 1, 'duration' => 10])->assertOk();
    }

    /**
     * REGRESSÃO (LOW, herdada do #219): perguntas, observações e feedback eram
     * aceites em vídeos que o formando ainda não desbloqueou — a página nem
     * sequer os deixa abrir. Passa a ser 403, como no progresso/conclusão.
     */
    public function test_qa_note_and_feedback_are_rejected_on_locked_videos(): void
    {
        $module = $this->makeModule();
        $v1 = $this->makeVideo($module, null, 0, 'V1', 10.0);
        $v2 = $this->makeVideo($module, null, 1, 'V2', 10.0);

        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.formacao.question', $v2->id), ['body' => 'Pergunta num vídeo bloqueado'])
            ->assertStatus(403);
        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.formacao.note', $v2->id), ['body' => 'Nota num vídeo bloqueado'])
            ->assertStatus(403);
        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.formacao.feedback', $v2->id), ['rating' => 5])
            ->assertStatus(403);

        $this->assertDatabaseCount('academy_video_questions', 0);
        $this->assertDatabaseCount('academy_video_notes', 0);
        $this->assertDatabaseCount('academy_video_feedback', 0);

        // Depois de desbloqueado, tudo volta a ser aceite.
        $this->watchAndComplete($v1);

        $this->actingAs($this->trainee)
            ->post(route('academy.trainee.formacao.question', $v2->id), ['body' => 'Agora já posso perguntar'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('academy_video_questions', 1);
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
