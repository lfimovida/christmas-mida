<?php

namespace Tests\Feature;

use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyVideoGeneration;
use App\Models\User;
use App\Notifications\AcademyVideoReadyNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100445 — a Academia pede à Mida o vídeo de um módulo a partir de um guião;
 * um worker externo gera-o e devolve-o pelo callback com o token do pedido.
 */
class AcademyVideoGenerationTest extends TestCase
{
    use RefreshDatabase;

    private const WORKER = 'https://video-worker.test';

    private User $director;
    private AcademyModule $module;

    /** O que o worker falso responde, e o último token que recebeu. */
    private int $workerStatus = 202;
    private array $workerBody = ['status' => 'queued'];
    private ?string $lastToken = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.academy_video_generation' => true]); // LF-100597
        // A migração cria o aviso desligado (LF-100597): estes testes querem-no ligado.
        \App\Models\EmailNotificationSetting::whereIn('email_notification_type_id', \App\Models\EmailNotificationType::where('key', 'academy_video_ready')->pluck('id'))->update(['is_enabled' => true]);

        foreach (['AcademyDirector', 'Coordinator', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');
        $this->module = AcademyModule::create(['nome' => 'Dia 4', 'tipo' => 'consultor', 'ordem' => 0]);

        config([
            'services.academy_video.worker_url' => self::WORKER,
            'services.academy_video.worker_token' => 'worker-secret',
        ]);
        Storage::fake('private');
        Storage::fake('public');
        Notification::fake();

        // Um só fake (o Http::fake acumula e o primeiro que casa ganha): os
        // testes mudam a resposta pelas propriedades.
        Http::fake([
            self::WORKER.'/api/videos' => function ($request) {
                $this->lastToken = $request['callback_token'];

                return Http::response($this->workerBody, $this->workerStatus);
            },
        ]);
    }

    /** Pede o vídeo; o pedido fica em espera e o cron (`$sync`) entrega-o ao worker. */
    private function requestVideo(array $overrides = [], bool $sync = true)
    {
        $response = $this->actingAs($this->director)->post(route('academy.modules.video-generations.store', $this->module->id), $overrides + [
            'titulo' => 'ITA e ITP',
            'script' => "Olá! Neste vídeo vamos ver a ITA.\n\n**ITA.** Invalidez total e absoluta.",
        ]);
        if ($sync) {
            $this->artisan('academy:video-generations-sync')->assertSuccessful();
        }

        return $response;
    }

    private function deliver(AcademyVideoGeneration $g, ?string $token, array $fields)
    {
        return $this->withToken((string) $token)->post('/api/academia-videos/'.$g->uuid, $fields, ['Accept' => 'application/json']);
    }

    private function mp4(): UploadedFile
    {
        return UploadedFile::fake()->create('video.mp4', 300, 'video/mp4');
    }

    public function test_the_director_requests_a_video_and_the_worker_gets_the_script(): void
    {

        $this->requestVideo()->assertRedirect()->assertSessionHas('success');

        $g = AcademyVideoGeneration::sole();
        $this->assertSame(AcademyVideoGeneration::GENERATING, $g->status);
        $this->assertSame(1, $g->version);
        $this->assertSame($this->director->id, $g->requested_by);
        $this->assertNotNull($g->dispatched_at);
        // O token só existe no worker: a base de dados guarda o sha256.
        $this->assertSame(hash('sha256', $this->lastToken), $g->callback_token_hash);

        Http::assertSent(fn ($r) => $r->url() === self::WORKER.'/api/videos'
            && $r->hasHeader('Authorization', 'Bearer worker-secret')
            && $r['uuid'] === $g->uuid
            && str_contains($r['script'], '**ITA.**')
            && $r['callback_url'] === url('/api/academia-videos/'.$g->uuid)
            && $r['draft'] === true);
    }

    public function test_only_academy_management_can_request_a_video(): void
    {
        $coordinator = User::factory()->create();
        $coordinator->assignRole('Coordinator');

        $this->actingAs($coordinator)
            ->post(route('academy.modules.video-generations.store', $this->module->id), ['titulo' => 'X', 'script' => 'Y'])
            // O RoleMiddleware recusa com redirecionamento para o início.
            ->assertRedirect(route('homepage'));
        $this->assertSame(0, AcademyVideoGeneration::count());
        Http::assertNothingSent();
    }

    public function test_a_script_over_the_limit_is_refused(): void
    {

        $this->requestVideo(['script' => str_repeat('a', AcademyVideoGeneration::MAX_SCRIPT_CHARS + 1)])
            ->assertSessionHasErrors('script');
        Http::assertNothingSent();
    }

    public function test_a_section_of_another_module_is_refused(): void
    {
        $other = AcademyModule::create(['nome' => 'Outro', 'tipo' => 'consultor', 'ordem' => 1]);
        $foreign = $other->sections()->create(['titulo' => 'Alheia', 'ordem' => 0]);

        $this->requestVideo(['section_id' => $foreign->id])->assertSessionHasErrors('section_id');
    }

    public function test_without_a_worker_the_request_waits_and_the_sync_delivers_it_later(): void
    {
        config(['services.academy_video.worker_url' => '']);

        $this->requestVideo()->assertSessionHas('success');
        $g = AcademyVideoGeneration::sole();
        $this->assertSame(AcademyVideoGeneration::QUEUED, $g->status);
        Http::assertNothingSent();

        config(['services.academy_video.worker_url' => self::WORKER]);
        $this->artisan('academy:video-generations-sync')->assertSuccessful();

        $this->assertSame(AcademyVideoGeneration::GENERATING, $g->refresh()->status);
    }

    public function test_a_worker_5xx_stays_queued_but_a_4xx_fails_and_tells_the_requester(): void
    {
        $this->workerStatus = 503;
        $this->workerBody = ['error' => 'busy'];
        $this->requestVideo();
        $this->assertSame(AcademyVideoGeneration::QUEUED, AcademyVideoGeneration::sole()->status);

        AcademyVideoGeneration::query()->delete();
        $this->workerStatus = 422;
        $this->workerBody = ['error' => 'script vazio'];
        $this->requestVideo();

        $g = AcademyVideoGeneration::sole();
        $this->assertSame(AcademyVideoGeneration::FAILED, $g->status);
        $this->assertStringContainsString('script vazio', $g->error);
        Notification::assertSentTo($this->director, AcademyVideoReadyNotification::class);
    }

    public function test_the_ready_callback_puts_the_video_in_the_module_and_tells_the_requester(): void
    {
        $section = $this->module->sections()->create(['titulo' => 'Coberturas', 'ordem' => 0]);
        $this->requestVideo(['section_id' => $section->id]);
        $g = AcademyVideoGeneration::sole();
        $token = $this->lastToken;

        $this->deliver($g, $token, ['status' => 'ready', 'duration' => '158.8', 'video' => $this->mp4()])
            ->assertOk()->assertJsonPath('ok', true);

        $video = AcademyModuleVideo::sole();
        $this->assertSame($this->module->id, $video->module_id);
        $this->assertSame('ITA e ITP', $video->titulo);
        $this->assertSame($section->id, $video->section_id);
        $this->assertEqualsWithDelta(158.8, $video->duration, 0.01);
        Storage::disk('private')->assertExists($video->path);
        Storage::disk('public')->assertMissing($video->path);

        $g->refresh();
        $this->assertSame(AcademyVideoGeneration::READY, $g->status);
        $this->assertSame($video->id, $g->video_id);
        Notification::assertSentTo($this->director, AcademyVideoReadyNotification::class);
    }

    public function test_a_repeated_delivery_does_not_add_the_video_twice(): void
    {
        $this->requestVideo();
        $g = AcademyVideoGeneration::sole();
        $token = $this->lastToken;

        $this->deliver($g, $token, ['status' => 'ready', 'video' => $this->mp4(), 'duration' => 10])->assertOk();
        $this->deliver($g, $token, ['status' => 'ready', 'video' => $this->mp4(), 'duration' => 10])->assertOk();

        $this->assertSame(1, AcademyModuleVideo::count());
        $this->assertCount(1, Storage::disk('private')->allFiles('academy/module-videos'));
    }

    public function test_a_new_version_replaces_the_previous_video_in_place(): void
    {
        $this->requestVideo();
        $v1 = AcademyVideoGeneration::sole();
        $token1 = $this->lastToken;
        $this->deliver($v1, $token1, ['status' => 'ready', 'video' => $this->mp4(), 'duration' => 100])->assertOk();
        $video = AcademyModuleVideo::sole();
        $oldPath = $video->path;

        $this->requestVideo(['script' => 'Guião corrigido.']);
        $v2 = AcademyVideoGeneration::where('version', 2)->sole();
        $token2 = $this->lastToken;
        $this->deliver($v2, $token2, ['status' => 'ready', 'video' => $this->mp4(), 'duration' => 120])->assertOk();

        // A mesma linha (o mesmo lugar no módulo), ficheiro novo, o antigo apagado.
        $this->assertSame(1, AcademyModuleVideo::count());
        $video->refresh();
        $this->assertNotSame($oldPath, $video->path);
        $this->assertEqualsWithDelta(120, $video->duration, 0.01);
        Storage::disk('private')->assertMissing($oldPath);
        // O guião da versão 1 fica no histórico.
        $this->assertStringContainsString('Neste vídeo', $v1->refresh()->script);
    }

    public function test_the_callback_needs_the_token_of_that_request(): void
    {
        $this->requestVideo();
        $a = AcademyVideoGeneration::sole();
        $this->requestVideo(['titulo' => 'Outro vídeo']);
        $b = AcademyVideoGeneration::where('titulo', 'Outro vídeo')->sole();
        $tokenB = $this->lastToken;

        $this->deliver($a, null, ['status' => 'failed'])->assertStatus(401);
        $this->deliver($a, 'worker-secret', ['status' => 'failed'])->assertStatus(401);
        $this->deliver($a, $tokenB, ['status' => 'ready', 'video' => $this->mp4()])->assertStatus(401);

        $this->assertSame(AcademyVideoGeneration::GENERATING, $a->refresh()->status);
        $this->assertSame(0, AcademyModuleVideo::count());
        $this->assertSame(AcademyVideoGeneration::GENERATING, $b->refresh()->status);
    }

    public function test_an_unknown_request_or_a_deleted_module_answers_410(): void
    {
        $this->withToken('x')->post('/api/academia-videos/'.\Illuminate\Support\Str::uuid(), ['status' => 'failed'])->assertStatus(410);

        $this->requestVideo();
        $g = AcademyVideoGeneration::sole();
        $token = $this->lastToken;
        AcademyModule::whereKey($this->module->id)->delete();

        $this->deliver($g, $token, ['status' => 'ready', 'video' => $this->mp4()])->assertStatus(410);
    }

    public function test_ready_without_a_video_file_is_refused(): void
    {
        $this->requestVideo();
        $g = AcademyVideoGeneration::sole();
        $token = $this->lastToken;

        $this->deliver($g, $token, ['status' => 'ready'])->assertStatus(422);
        $this->deliver($g, $token, ['status' => 'ready', 'video' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])->assertStatus(422);
        $this->assertSame(AcademyVideoGeneration::GENERATING, $g->refresh()->status);
    }

    public function test_the_worker_can_report_a_failure_and_the_director_retries(): void
    {
        $this->requestVideo();
        $g = AcademyVideoGeneration::sole();
        $token = $this->lastToken;

        $this->deliver($g, $token, ['status' => 'failed', 'error' => 'Azure TTS HTTP 401'])->assertOk();
        $g->refresh();
        $this->assertSame(AcademyVideoGeneration::FAILED, $g->status);
        $this->assertSame('Azure TTS HTTP 401', $g->error);
        Notification::assertSentTo($this->director, AcademyVideoReadyNotification::class);

        $this->actingAs($this->director)
            ->post(route('academy.modules.video-generations.retry', [$this->module->id, $g->id]))
            ->assertRedirect();
        $this->artisan('academy:video-generations-sync')->assertSuccessful();
        $newToken = $this->lastToken;
        $g->refresh();
        $this->assertSame(AcademyVideoGeneration::GENERATING, $g->status);
        $this->assertSame(1, $g->version);
        // O token antigo deixou de abrir o pedido.
        $this->deliver($g, $token, ['status' => 'failed'])->assertStatus(401);
        $this->deliver($g, $newToken, ['status' => 'generating'])->assertOk();
    }

    public function test_the_sync_gives_up_on_requests_that_never_came_back(): void
    {
        $this->requestVideo();
        $g = AcademyVideoGeneration::sole();
        $token = $this->lastToken;
        $g->forceFill(['dispatched_at' => now()->subHours(7)])->save();

        $this->artisan('academy:video-generations-sync')->assertSuccessful();

        $this->assertSame(AcademyVideoGeneration::FAILED, $g->refresh()->status);
        Notification::assertSentTo($this->director, AcademyVideoReadyNotification::class);
    }

    public function test_saving_the_module_form_keeps_a_video_generated_after_the_page_opened(): void
    {
        $old = $this->module->videos()->create(['titulo' => 'Antigo', 'path' => 'academy/module-videos/a.mp4', 'ordem' => 0, 'duration' => 10]);
        $removed = $this->module->videos()->create(['titulo' => 'A remover', 'path' => 'academy/module-videos/b.mp4', 'ordem' => 1, 'duration' => 10]);
        // A página abriu com estes dois; entretanto a Mida acrescentou um.
        $generated = $this->module->videos()->create(['titulo' => 'Da Mida', 'path' => 'academy/module-videos/c.mp4', 'ordem' => 2, 'duration' => 10]);

        $this->actingAs($this->director)->patch(route('academy.modules.update', $this->module->id), [
            'nome' => 'Dia 4', 'tipo' => 'consultor', 'ordem' => 0, 'is_active' => true,
            'loaded_video_ids' => $old->id.','.$removed->id,
            'videos' => [['id' => $old->id, 'titulo' => 'Antigo']],
        ])->assertRedirect();

        $this->assertNotNull(AcademyModuleVideo::find($old->id));
        $this->assertNull(AcademyModuleVideo::find($removed->id), 'o vídeo que o staff tirou sai');
        $this->assertNotNull(AcademyModuleVideo::find($generated->id), 'o vídeo gerado entretanto fica');
    }

    public function test_the_edit_page_lists_the_requests_without_the_token(): void
    {
        $this->requestVideo();

        $this->actingAs($this->director)->get(route('academy.modules.edit', $this->module->id))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Academy/Modules/Edit')
                ->where('videoGeneratorConfigured', true)
                ->has('videoGenerations', 1)
                ->where('videoGenerations.0.status', 'generating')
                ->missing('videoGenerations.0.callback_token_hash'));
    }

    public function test_requesting_a_video_does_not_call_the_worker_inside_the_web_request(): void
    {
        $this->requestVideo([], false)->assertRedirect()->assertSessionHas('success');

        Http::assertNothingSent();
        $g = AcademyVideoGeneration::sole();
        $this->assertSame(AcademyVideoGeneration::QUEUED, $g->status);
        $this->assertSame(0, $g->attempts);
    }

    public function test_a_retry_survives_the_give_up_sweep(): void
    {
        $this->requestVideo();
        $g = AcademyVideoGeneration::sole();
        $token = $this->lastToken;
        $this->deliver($g, $token, ['status' => 'failed', 'error' => 'boom'])->assertOk();
        // O pedido original tem 2 h: já passou o prazo de desistência.
        AcademyVideoGeneration::whereKey($g->id)->update(['created_at' => now()->subHours(2), 'dispatched_at' => now()->subHours(2)]);
        $this->workerStatus = 503;

        $this->actingAs($this->director)
            ->post(route('academy.modules.video-generations.retry', [$this->module->id, $g->id]))
            ->assertRedirect();
        $this->artisan('academy:video-generations-sync')->assertSuccessful();

        // Voltou à fila (o worker devolveu 503) e a varredura não o matou logo.
        $this->assertSame(AcademyVideoGeneration::QUEUED, $g->refresh()->status);
    }

    public function test_an_older_version_landing_after_a_newer_one_leaves_the_module_video_alone(): void
    {
        $this->requestVideo();
        $v1 = AcademyVideoGeneration::sole();
        $token1 = $this->lastToken;
        $this->requestVideo(['script' => 'Guião v2.']);
        $v2 = AcademyVideoGeneration::where('version', 2)->sole();
        $token2 = $this->lastToken;

        $this->deliver($v2, $token2, ['status' => 'ready', 'video' => $this->mp4(), 'duration' => 120])->assertOk();
        $video = AcademyModuleVideo::sole();
        $v2Path = $video->path;
        $v2Name = $video->original_name;

        // A v1 chega depois da v2.
        $this->deliver($v1, $token1, ['status' => 'ready', 'video' => $this->mp4(), 'duration' => 50])->assertOk();

        $video->refresh();
        $this->assertSame(1, AcademyModuleVideo::count());
        $this->assertSame($v2Path, $video->path);
        $this->assertSame($v2Name, $video->original_name);
        $this->assertEqualsWithDelta(120, $video->duration, 0.01);
        $this->assertSame($video->id, $v2->refresh()->video_id);
        $this->assertSame('superseded', $v1->refresh()->status);
        $this->assertNull($v1->video_id);
        $this->assertCount(1, Storage::disk('private')->allFiles('academy/module-videos'));
        // Uma entrega repetida da v1 continua inofensiva.
        $this->deliver($v1, $token1, ['status' => 'ready', 'video' => $this->mp4(), 'duration' => 50])->assertOk();
        $this->assertSame($v2Path, $video->refresh()->path);
    }

    public function test_an_in_place_replacement_applies_the_section_and_order_of_the_new_generation(): void
    {
        $a = $this->module->sections()->create(['titulo' => 'A', 'ordem' => 0]);
        $b = $this->module->sections()->create(['titulo' => 'B', 'ordem' => 1]);
        $this->requestVideo(['section_id' => $a->id]);
        $v1 = AcademyVideoGeneration::sole();
        $this->deliver($v1, $this->lastToken, ['status' => 'ready', 'video' => $this->mp4()])->assertOk();
        $video = AcademyModuleVideo::sole();
        $this->assertSame($a->id, $video->section_id);

        $this->requestVideo(['script' => 'v2', 'section_id' => $b->id]);
        $v2 = AcademyVideoGeneration::where('version', 2)->sole();
        $this->deliver($v2, $this->lastToken, ['status' => 'ready', 'video' => $this->mp4()])->assertOk();

        $video->refresh();
        $this->assertSame($b->id, $video->section_id);
        $this->assertSame(1, AcademyModuleVideo::count());
    }

    public function test_the_email_settings_dropdown_label_for_requested_by_names_both_uses(): void
    {
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)->get(route('admin.email-settings.index'))
            ->assertInertia(function ($page) {
                $label = $page->toArray()['props']['userRelatedFields']['requested_by'];
                $this->assertStringContainsString('vídeo', $label);
                $this->assertStringContainsString('reunião', $label);
            });
    }
}
