<?php

namespace Tests\Feature;

use App\Models\AcademyModule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100061 — Academia module video uploads.
 *
 * The per-file limit is config-driven (academy.video_max_upload_mb) and
 * bounded by PHP's own limits; a POST bigger than post_max_size must fail
 * gracefully (redirect back with an upload_error flag for Inertia, a friendly
 * 413 page otherwise) instead of a crash page.
 */
class AcademyVideoUploadLimitTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('AcademyDirector', 'web');
        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');

        Storage::fake('public');
    }

    public function test_video_over_configured_limit_is_rejected_with_limit_in_message(): void
    {
        config(['academy.video_max_upload_mb' => 1]);

        $response = $this->actingAs($this->director)
            ->from(route('academy.modules.create'))
            ->post(route('academy.modules.store'), [
                'nome' => 'Módulo de teste',
                'tipo' => 'consultor',
                'ordem' => 0,
                'videos' => [
                    ['titulo' => 'Grande demais', 'file' => UploadedFile::fake()->create('video.mp4', 2048, 'video/mp4')],
                ],
            ]);

        $response->assertRedirect(route('academy.modules.create'));
        $response->assertSessionHasErrors([
            'videos.0.file' => 'O vídeo excede o limite de 1 MB.',
        ]);
        $this->assertDatabaseCount('academy_modules', 0);
    }

    public function test_video_under_configured_limit_is_accepted(): void
    {
        config(['academy.video_max_upload_mb' => 1]);

        $response = $this->actingAs($this->director)
            ->post(route('academy.modules.store'), [
                'nome' => 'Módulo de teste',
                'tipo' => 'consultor',
                'ordem' => 0,
                'videos' => [
                    ['titulo' => 'Pequeno', 'duration' => 120, 'file' => UploadedFile::fake()->create('video.mp4', 512, 'video/mp4')],
                ],
            ]);

        $response->assertRedirect(route('academy.modules.index'));
        $response->assertSessionHasNoErrors();

        $module = AcademyModule::first();
        $this->assertNotNull($module);
        $this->assertCount(1, $module->videos);
        $this->assertEqualsWithDelta(120.0, (float) $module->videos->first()->duration, 0.01);
    }

    /**
     * LF-271 (segurança do no-skip): a duração autoritativa é OBRIGATÓRIA no
     * upload. Sem ela o servidor não tem como validar o "visto até ao fim" — e
     * como já não aceita a duração enviada pelo cliente, o vídeo entraria no
     * catálogo impossível de concluir (falha fechada). O formulário já a marca
     * com "*"; a validação passa a dizer o mesmo.
     */
    public function test_video_upload_requires_authoritative_duration(): void
    {
        config(['academy.video_max_upload_mb' => 64]);

        $response = $this->actingAs($this->director)
            ->from(route('academy.modules.create'))
            ->post(route('academy.modules.store'), [
                'nome' => 'Módulo sem duração',
                'tipo' => 'consultor',
                'ordem' => 0,
                'videos' => [
                    ['titulo' => 'Sem duração', 'file' => UploadedFile::fake()->create('video.mp4', 512, 'video/mp4')],
                ],
            ]);

        $response->assertRedirect(route('academy.modules.create'));
        $response->assertSessionHasErrors('videos.0.duration');
        $this->assertDatabaseCount('academy_modules', 0);
    }

    public function test_post_over_php_limit_redirects_back_with_upload_error_flag_for_inertia(): void
    {
        config(['academy.video_max_upload_mb' => 64]);

        // ValidatePostSize (global middleware) throws PostTooLargeException
        // from CONTENT_LENGTH alone, before auth/session run — exactly what
        // happens in production when a POST exceeds post_max_size.
        $referer = 'http://localhost/academia/modulos/criar';

        $response = $this->call('POST', route('academy.modules.store'), [], [], [], [
            'HTTP_X_INERTIA' => 'true',
            'HTTP_REFERER' => $referer,
            'CONTENT_LENGTH' => 99999999999,
        ]);

        $response->assertStatus(303);
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith($referer, $location);
        $this->assertStringContainsString('upload_error=', $location);

        // Regression guard: follow the redirect and assert the Create page
        // actually receives uploadTooLarge=true. Previously the controller read
        // the flag with ->boolean(), and filter_var("64", FILTER_VALIDATE_BOOLEAN)
        // is false — so the red banner silently never rendered.
        $follow = $this->actingAs($this->director)->get($location);

        // maxUploadMb itself is min(config, PHP ini) and so depends on the
        // runner's ini — the load-bearing assertion is that the flag arrives true.
        $follow->assertInertia(fn (Assert $page) => $page
            ->component('Academy/Modules/Create')
            ->where('uploadTooLarge', true)
        );
    }

    public function test_non_academy_oversized_upload_gets_generic_message_without_academy_number(): void
    {
        // An app-wide handler must not quote the academy limit on unrelated
        // routes (documents/avatar/microsite/leads).
        $response = $this->call('POST', '/some/other/upload', [], [], [], [
            'CONTENT_LENGTH' => 99999999999,
        ]);

        $response->assertStatus(413);
        $response->assertSee('demasiado grande', false);
        $response->assertDontSee('limite atual', false);
    }

    public function test_post_over_php_limit_renders_friendly_413_for_plain_requests(): void
    {
        $response = $this->call('POST', route('academy.modules.store'), [], [], [], [
            'CONTENT_LENGTH' => 99999999999,
        ]);

        $response->assertStatus(413);
        $response->assertSee('demasiado grande', false);
        $response->assertSee('limite atual', false);
    }
}
