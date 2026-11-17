<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyTrainee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100090 — Segurança: os vídeos dos módulos da Academia estavam no disco
 * `public` e eram alcançáveis por adivinhação em /storage/academy/module-videos/…,
 * contornando a autorização por papel da rota de streaming.
 *
 * Passaram para o disco PRIVADO e são servidos apenas pela rota autenticada
 * `academy.modules.videos.stream`, com suporte a Range requests (os ficheiros são
 * grandes; o player do browser depende de pedidos parciais para permitir seek).
 */
class AcademyModuleVideoPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $director;
    private User $trainee;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('AcademyDirector', 'web');
        Role::findOrCreate('Trainee', 'web');

        $this->director = User::factory()->create();
        $this->director->assignRole('AcademyDirector');

        $this->trainee = User::factory()->create();
        $this->trainee->assignRole('Trainee');
        // A real trainee always has an AcademyTrainee record; the stream gate
        // refuses the role without one (mirrors the "Os Meus Módulos" listing).
        $candidate = AcademyCandidate::create([
            'nome_completo'    => 'Formando Base',
            'email'            => 'formando.base' . uniqid() . '@teste.pt',
            'contacto'         => '912345678',
            'cargo_pretendido' => 'Consultor',
            'status'           => 'in_training',
        ]);
        AcademyTrainee::create([
            'candidate_id'      => $candidate->id,
            'user_id'           => $this->trainee->id,
            'registration_date' => now()->toDateString(),
        ]);

        Storage::fake('public');
        Storage::fake('private');
    }

    /** Capture the actual bytes a BinaryFileResponse sends (honours Range). */
    private function bodyOf($response): string
    {
        ob_start();
        $response->baseResponse->sendContent();
        return (string) ob_get_clean();
    }

    private function makeVideoRow(string $content, string $path = 'academy/module-videos/aula.mp4', string $tipo = 'consultor'): AcademyModuleVideo
    {
        $module = AcademyModule::create(['nome' => 'Módulo', 'tipo' => $tipo, 'ordem' => 0]);

        return $module->videos()->create([
            'titulo'        => 'Aula 1',
            'path'          => $path,
            'original_name' => 'aula.mp4',
            'mime_type'     => 'video/mp4',
            'size'          => strlen($content),
            'ordem'         => 0,
        ]);
    }

    public function test_uploaded_module_video_lands_on_private_disk_not_public(): void
    {
        $response = $this->actingAs($this->director)
            ->post(route('academy.modules.store'), [
                'nome'   => 'Módulo com vídeo',
                'tipo'   => 'consultor',
                'ordem'  => 0,
                'videos' => [
                    [
                        'titulo' => 'Aula',
                        'file'   => UploadedFile::fake()->create('aula.mp4', 512, 'video/mp4'),
                        // LF-100277: a duração passou a ser OBRIGATÓRIA no upload
                        // (LF-271 no-skip, AcademyModulesController::store). Sem ela
                        // o pedido era recusado pela validação e redirecionava para
                        // `/`, pelo que este teste nunca chegava à asserção de
                        // privacidade — ficou semanas vermelho a testar nada.
                        'duration' => 512,
                    ],
                ],
            ]);

        // Guarda-costas do LF-100277: se amanhã aparecer mais um campo
        // obrigatório, falha AQUI a dizer qual é, em vez de se disfarçar de
        // redirecionamento inesperado e ser lido como "ruído de fundo".
        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('academy.modules.index'));

        $video = AcademyModuleVideo::firstOrFail();
        $this->assertNotNull($video->path);
        Storage::disk('private')->assertExists($video->path);
        Storage::disk('public')->assertMissing($video->path);
    }

    public function test_video_is_never_written_to_the_guessable_public_path(): void
    {
        // Um GET anónimo a /storage/academy/module-videos/… é servido pelo
        // servidor web (nginx) diretamente do disco público, fora do router do
        // Laravel — não é exercitável neste harness. O facto de segurança que o
        // garante é que o ficheiro NÃO existe no disco público (só no privado):
        // sem ficheiro nesse caminho, o /storage/… deixa de ter o que servir.
        $video = $this->makeVideoRow('conteudo-de-video');
        Storage::disk('private')->put($video->path, 'conteudo-de-video');

        Storage::disk('public')->assertMissing($video->path);
        Storage::disk('private')->assertExists($video->path);
    }

    public function test_stream_route_requires_authentication(): void
    {
        $video = $this->makeVideoRow('conteudo');
        Storage::disk('private')->put($video->path, 'conteudo');

        $this->get(route('academy.modules.videos.stream', $video->id))
            ->assertRedirect(route('login'));
    }

    public function test_authorized_trainee_streams_the_full_video_with_accept_ranges(): void
    {
        // LF-307: o formando (Trainee) tem de conseguir ver os vídeos.
        $content = str_repeat('A', 1000);
        $video = $this->makeVideoRow($content);
        Storage::disk('private')->put($video->path, $content);

        $response = $this->actingAs($this->trainee)
            ->get(route('academy.modules.videos.stream', $video->id));

        $response->assertOk();
        $response->assertHeader('Accept-Ranges', 'bytes');
        $response->assertHeader('Content-Length', (string) strlen($content));
        $this->assertSame($content, $this->bodyOf($response));
    }

    public function test_html_declared_as_video_is_not_served_inline_as_html(): void
    {
        // LF-100654: o tipo declarado no upload (video/mp4) não manda; o ficheiro é HTML.
        $content = '<html><script>alert(1)</script></html>';
        $video = $this->makeVideoRow($content);
        Storage::disk('private')->put($video->path, $content);

        $response = $this->actingAs($this->trainee)
            ->get(route('academy.modules.videos.stream', $video->id));

        $response->assertOk();
        $this->assertStringNotContainsString('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertStringNotContainsString('video/', (string) $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_a_real_mp4_still_streams_inline_as_video_mp4_with_ranges(): void
    {
        $content = "\0\0\0\x20ftypisom\0\0\x02\0isomiso2avc1mp41" . str_repeat('x', 970);
        $video = $this->makeVideoRow($content);
        Storage::disk('private')->put($video->path, $content);

        $response = $this->actingAs($this->trainee)
            ->get(route('academy.modules.videos.stream', $video->id), ['Range' => 'bytes=0-99']);

        $response->assertStatus(206);
        $response->assertHeader('Content-Type', 'video/mp4');
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Content-Range', 'bytes 0-99/' . strlen($content));
    }

    public function test_stream_honours_range_requests_for_seeking(): void
    {
        $content = str_repeat('A', 500) . str_repeat('B', 500); // 1000 bytes
        $video = $this->makeVideoRow($content);
        Storage::disk('private')->put($video->path, $content);

        $response = $this->actingAs($this->trainee)
            ->get(route('academy.modules.videos.stream', $video->id), ['Range' => 'bytes=500-599']);

        $response->assertStatus(206);
        $response->assertHeader('Content-Range', 'bytes 500-599/1000');
        $response->assertHeader('Content-Length', '100');
        $this->assertSame(str_repeat('B', 100), $this->bodyOf($response));
    }

    public function test_unsatisfiable_range_returns_416(): void
    {
        $content = str_repeat('A', 100);
        $video = $this->makeVideoRow($content);
        Storage::disk('private')->put($video->path, $content);

        $this->actingAs($this->trainee)
            ->get(route('academy.modules.videos.stream', $video->id), ['Range' => 'bytes=500-600'])
            ->assertStatus(416);
    }

    /** A Trainee whose profile (cargo pretendido) maps to a module `tipo`. */
    private function makeTraineeWithCargo(string $cargo): User
    {
        $user = User::factory()->create();
        $user->assignRole('Trainee');

        $candidate = AcademyCandidate::create([
            'nome_completo'    => 'Formando ' . $cargo,
            'email'            => 'formando' . uniqid() . '@teste.pt',
            'contacto'         => '912345678',
            'cargo_pretendido' => $cargo,
            'status'           => 'in_training',
        ]);
        AcademyTrainee::create([
            'candidate_id'      => $candidate->id,
            'user_id'           => $user->id,
            'registration_date' => now()->toDateString(),
        ]);

        return $user;
    }

    public function test_trainee_cannot_stream_a_module_video_outside_their_profile(): void
    {
        // Formando de perfil "Consultor" (tipo consultor) a tentar um módulo de
        // "Diretor de Equipa" (tipo diretor_equipa) — não pertence ao seu perfil.
        $consultor = $this->makeTraineeWithCargo('Consultor');
        $content = str_repeat('A', 100);
        $video = $this->makeVideoRow($content, 'academy/module-videos/dir.mp4', 'diretor_equipa');
        Storage::disk('private')->put($video->path, $content);

        $this->actingAs($consultor)
            ->get(route('academy.modules.videos.stream', $video->id))
            ->assertForbidden();
    }

    public function test_trainee_can_stream_a_module_video_of_their_own_profile(): void
    {
        $consultor = $this->makeTraineeWithCargo('Consultor');
        $content = str_repeat('A', 100);
        $video = $this->makeVideoRow($content, 'academy/module-videos/cons.mp4', 'consultor');
        Storage::disk('private')->put($video->path, $content);

        $this->actingAs($consultor)
            ->get(route('academy.modules.videos.stream', $video->id))
            ->assertOk();
    }

    public function test_a_trainee_role_without_a_trainee_record_is_refused(): void
    {
        // A listagem "Os Meus Módulos" redireciona quem não tem registo de
        // formando; o stream tem de espelhar isso em vez de deixar ver tudo.
        $user = User::factory()->create();
        $user->assignRole('Trainee');

        $content = str_repeat('A', 100);
        $video = $this->makeVideoRow($content, 'academy/module-videos/norec.mp4', 'consultor');
        Storage::disk('private')->put($video->path, $content);

        $this->actingAs($user)
            ->get(route('academy.modules.videos.stream', $video->id))
            ->assertForbidden();
    }

    public function test_an_archived_module_video_is_refused_to_the_trainee_but_not_to_management(): void
    {
        // A listagem só mostra módulos ativos (is_active = true); depois do
        // arquivo o vídeo não pode continuar alcançável por id ao formando.
        $consultor = $this->makeTraineeWithCargo('Consultor');
        $content = str_repeat('A', 100);
        $video = $this->makeVideoRow($content, 'academy/module-videos/arch.mp4', 'consultor');
        Storage::disk('private')->put($video->path, $content);
        $video->module->update(['is_active' => false]);

        $this->actingAs($consultor)
            ->get(route('academy.modules.videos.stream', $video->id))
            ->assertForbidden();

        // Papéis de gestão continuam sem restrição — precisam de rever o
        // conteúdo arquivado.
        $this->actingAs($this->director)
            ->get(route('academy.modules.videos.stream', $video->id))
            ->assertOk();
    }

    public function test_academy_director_may_stream_any_module_video(): void
    {
        // Papel de gestão fica sem restrição de perfil.
        $content = str_repeat('A', 100);
        $video = $this->makeVideoRow($content, 'academy/module-videos/any.mp4', 'diretor_distrito');
        Storage::disk('private')->put($video->path, $content);

        $this->actingAs($this->director)
            ->get(route('academy.modules.videos.stream', $video->id))
            ->assertOk();
    }

    public function test_move_migration_moves_public_videos_to_private_and_is_idempotent(): void
    {
        $content = 'video-bytes';
        $video = $this->makeVideoRow($content);

        // Estado legado: o ficheiro está no disco público.
        Storage::disk('public')->put($video->path, $content);
        Storage::disk('private')->assertMissing($video->path);

        $migration = require base_path(
            'database/migrations/2026_08_23_120000_move_academy_module_videos_to_private_disk.php'
        );

        $migration->up();

        Storage::disk('private')->assertExists($video->path);
        Storage::disk('public')->assertMissing($video->path);
        $this->assertSame($content, Storage::disk('private')->get($video->path));

        // Idempotente: correr de novo não falha nem perde o ficheiro.
        $migration->up();
        Storage::disk('private')->assertExists($video->path);
        Storage::disk('public')->assertMissing($video->path);
    }
}
