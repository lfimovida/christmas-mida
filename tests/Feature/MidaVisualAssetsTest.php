<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MidaVisualAssets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MidaVisualAssetsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('services.mida.visual_assets_enabled', true);
        Storage::fake('private');
    }

    private function manager(): User
    {
        $user = User::factory()->create();
        Permission::findOrCreate('manage mida visual assets', 'web');
        $user->givePermissionTo('manage mida visual assets');

        return $user;
    }

    private function glb(string $slot): UploadedFile
    {
        $name = $slot === 'bust' ? 'mida.glb' : 'mida-full.glb';

        return new UploadedFile(public_path("mida/avatar/{$name}"), $name, 'model/gltf-binary', null, true);
    }

    private function officeGlb(): UploadedFile
    {
        // No office GLB is available yet; the current full model supplies valid self-contained GLB bytes.
        return new UploadedFile(public_path('mida/avatar/mida-full.glb'), 'office.glb', 'model/gltf-binary', null, true);
    }

    private function release(User $manager, ?int $bustSource = null): int
    {
        $data = ['note' => 'Nova versão', 'full_glb' => $this->glb('full')];
        if ($bustSource) {
            $data['bust_source_release_id'] = $bustSource;
        } else {
            $data['bust_glb'] = $this->glb('bust');
        }
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), $data)->assertRedirect();

        return (int) DB::table('mida_visual_releases')->max('id');
    }

    public function test_permission_and_private_preview(): void
    {
        $manager = $this->manager();
        $other = User::factory()->create();
        $id = $this->release($manager);
        $release = DB::table('mida_visual_releases')->find($id);
        $bust = json_decode($release->bust, true);
        $file = route('admin.mida-assets.file', ['release' => $id, 'slot' => 'bust', 'hash' => $bust['hash']]);

        $this->actingAs($other)->get(route('admin.mida-assets.index'))->assertForbidden();
        $this->actingAs($other)->get(route('admin.mida-assets.preview', $id))->assertForbidden();
        $this->actingAs($other)->get($file)->assertForbidden();
        $this->actingAs($manager)->get(route('admin.mida-assets.preview', $id))->assertOk();
        $this->actingAs($manager)->get($file)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertNull(DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
    }

    public function test_3d_designer_manages_releases_through_the_dedicated_role_permission(): void
    {
        config()->set('services.mida.enabled', true);
        config()->set('services.mida.avatar_roles', 'CEO,MarketingDirector,3D Designer');
        $role = Role::findByName('3D Designer', 'web');
        $this->assertSame(['manage mida visual assets'], $role->permissions->pluck('name')->all());

        $designer = User::factory()->create();
        $designer->assignRole($role);
        $this->assertTrue($designer->getDirectPermissions()->isEmpty());
        $this->assertTrue($designer->can('manage mida visual assets'));

        $this->actingAs($designer)->get(route('admin.mida-assets.index'))->assertOk();
        $first = $this->release($designer);
        $this->actingAs($designer)->get(route('admin.mida-assets.preview', $first))->assertOk();
        $this->actingAs($designer)->post(route('admin.mida-assets.activate', $first), ['expected_revision' => 0])->assertRedirect();
        $asset = json_decode(DB::table('mida_visual_releases')->find($first)->bust, true);
        $this->actingAs($designer)->get(route('mida.visual-assets.file', [
            'release' => $first, 'slot' => 'bust', 'hash' => $asset['hash'],
        ]))->assertOk();
        $second = $this->release($designer, $first);
        $this->actingAs($designer)->post(route('admin.mida-assets.activate', $second), ['expected_revision' => 1])->assertRedirect();
        $this->actingAs($designer)->post(route('admin.mida-assets.activate', $first), ['expected_revision' => 2])->assertRedirect();

        $this->assertSame($first, (int) DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
        $this->assertSame(2, DB::table('mida_visual_releases')->count());
        // Negado por omissão (VisualDesignerAccess): fora da lista, 403.
        $this->actingAs($designer)->get(route('admin.general-settings.index'))->assertForbidden();

        $marketing = User::factory()->create();
        $marketing->assignRole(Role::findOrCreate('MarketingDirector', 'web'));
        $this->actingAs($marketing)->get(route('admin.mida-assets.index'))->assertForbidden();
    }

    public function test_upload_validation_reuse_activation_and_rollback(): void
    {
        $manager = $this->manager();
        $first = $this->release($manager);
        $second = $this->release($manager, $first);
        $one = DB::table('mida_visual_releases')->find($first);
        $two = DB::table('mida_visual_releases')->find($second);
        $this->assertSame(json_decode($one->bust, true)['path'], json_decode($two->bust, true)['path']);
        $this->assertSame($first, json_decode($two->bust, true)['source_release_id']);

        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $first), ['expected_revision' => 0])->assertRedirect();
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $second), ['expected_revision' => 0])->assertSessionHasErrors('expected_revision');
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $second), ['expected_revision' => 1])->assertRedirect();
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $first), ['expected_revision' => 2, 'reason' => 'Rollback'])->assertRedirect();

        $this->assertSame($first, (int) DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
        $this->assertSame(3, (int) DB::table('mida_visual_active')->where('id', 1)->value('revision'));
        $this->assertSame([$first, $second, $first], DB::table('mida_visual_activation_events')->orderBy('id')->pluck('to_release_id')->all());
        $this->assertSame('Rollback', DB::table('mida_visual_activation_events')->orderByDesc('id')->value('reason'));
    }

    public function test_inactive_release_can_be_removed_without_breaking_reused_assets(): void
    {
        $manager = $this->manager();
        $first = $this->release($manager);
        $second = $this->release($manager, $first);
        $asset = json_decode(DB::table('mida_visual_releases')->find($first)->bust, true);
        $previewFile = route('admin.mida-assets.file', ['release' => $first, 'slot' => 'bust', 'hash' => $asset['hash']]);

        $this->actingAs($manager)->delete(route('admin.mida-assets.destroy', $first))
            ->assertRedirect(route('admin.mida-assets.index'));

        $this->assertNotNull(DB::table('mida_visual_releases')->find($first)->deleted_at);
        $this->assertTrue(Storage::disk('private')->exists($asset['path']));
        $this->actingAs($manager)->get(route('admin.mida-assets.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Admin/MidaVisualAssets')
                ->has('releases', 1)->where('releases.0.id', $second)
                // A lista mostra o hash do ficheiro mas nunca o caminho interno.
                ->where('releases.0.bust.hash', $asset['hash'])
                ->missing('releases.0.bust.path')->missing('releases.0.full.path'));
        $this->actingAs($manager)->get(route('admin.mida-assets.preview', $first))->assertNotFound();
        $this->actingAs($manager)->get($previewFile)->assertNotFound();
        $this->actingAs($manager)->get(route('admin.mida-assets.preview', $second))->assertOk();
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $first), ['expected_revision' => 0])->assertNotFound();
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Origem removida', 'bust_source_release_id' => $first, 'full_glb' => $this->glb('full'),
        ])->assertSessionHasErrors('bust_source_release_id');
        $this->actingAs($manager)->delete(route('admin.mida-assets.destroy', $first))->assertNotFound();
    }

    public function test_active_release_cannot_be_removed_but_former_active_release_preserves_history(): void
    {
        config()->set('services.mida.enabled', true);
        Role::findOrCreate('CEO', 'web');
        $viewer = User::factory()->create();
        $viewer->assignRole('CEO');
        $manager = $this->manager();
        $first = $this->release($manager);
        $second = $this->release($manager);
        $asset = json_decode(DB::table('mida_visual_releases')->find($first)->bust, true);
        $oldUrl = route('mida.visual-assets.file', ['release' => $first, 'slot' => 'bust', 'hash' => $asset['hash']]);

        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $first), ['expected_revision' => 0])->assertRedirect();
        $this->actingAs($manager)->delete(route('admin.mida-assets.destroy', $first))->assertSessionHasErrors('release');
        $this->assertNull(DB::table('mida_visual_releases')->find($first)->deleted_at);

        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $second), ['expected_revision' => 1])->assertRedirect();
        $this->actingAs($manager)->delete(route('admin.mida-assets.destroy', $first))->assertRedirect();

        $this->assertSame($second, (int) DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
        $this->assertSame(2, DB::table('mida_visual_activation_events')->count());
        $this->assertNotNull(DB::table('mida_visual_releases')->find($first)->deleted_at);
        $this->actingAs($viewer)->get($oldUrl)->assertOk();
        $this->actingAs(User::factory()->create())->delete(route('admin.mida-assets.destroy', $second))->assertForbidden();
        $this->assertNull(DB::table('mida_visual_releases')->find($second)->deleted_at);
    }

    public function test_rejects_invalid_or_missing_assets_without_changing_active_release(): void
    {
        $manager = $this->manager();
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Bad', 'bust_glb' => UploadedFile::fake()->createWithContent('bad.glb', 'not a GLB'), 'full_glb' => $this->glb('full'),
        ])->assertSessionHasErrors('bust_glb');
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Bad', 'bust_glb' => UploadedFile::fake()->createWithContent('bad.exe', 'not a GLB'), 'full_glb' => $this->glb('full'),
        ])->assertSessionHasErrors('bust_glb');
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Bad', 'bust_glb' => UploadedFile::fake()->create('huge.glb', 32769), 'full_glb' => $this->glb('full'),
        ])->assertSessionHasErrors('bust_glb');
        $this->assertSame(0, DB::table('mida_visual_releases')->count());

        $id = $this->release($manager);
        $asset = json_decode(DB::table('mida_visual_releases')->find($id)->bust, true);
        Storage::disk('private')->delete($asset['path']);
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $id), ['expected_revision' => 0])->assertSessionHasErrors('expected_revision');
        $this->assertNull(DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
        $this->assertSame(0, DB::table('mida_visual_activation_events')->count());
    }

    public function test_post_above_php_limit_shows_upload_error_after_redirect(): void
    {
        $response = $this->call('POST', route('admin.mida-assets.store'), [], [], [], [
            'HTTP_X_INERTIA' => 'true',
            'HTTP_REFERER' => route('admin.mida-assets.index'),
            'CONTENT_LENGTH' => 99999999999,
        ]);

        $response->assertStatus(303);
        $response->assertRedirect(route('admin.mida-assets.index', ['upload_error' => 1]));

        $this->actingAs($this->manager())->get($response->headers->get('Location'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/MidaVisualAssets')
                ->where('uploadTooLarge', true)
            );
        $this->assertSame(0, DB::table('mida_visual_releases')->count());
    }

    public function test_php_rejected_file_has_explicit_upload_error(): void
    {
        $rejected = new UploadedFile(public_path('mida/avatar/mida.glb'), 'mida.glb', 'model/gltf-binary', UPLOAD_ERR_INI_SIZE, true);

        $this->actingAs($this->manager())->post(route('admin.mida-assets.store'), [
            'note' => 'Não criar', 'bust_glb' => $rejected, 'full_glb' => $this->glb('full'),
        ])->assertSessionHasErrors([
            'bust_glb' => 'O GLB excedeu o limite de upload do servidor ou não foi carregado. Reduza o tamanho e tente novamente.',
        ]);

        $this->assertSame(0, DB::table('mida_visual_releases')->count());
    }

    public function test_feature_flag_keeps_production_visuals_unchanged(): void
    {
        // Âncora: com a flag ligada, quem vê a Mida com avatar recebe a release ativa.
        config()->set('services.mida.enabled', true);
        Role::findOrCreate('CEO', 'web');
        $viewer = User::factory()->create();
        $viewer->assignRole('CEO');
        $this->actingAs($viewer)->get(route('mida.visual-assets.current'))->assertOk();

        config()->set('services.mida.visual_assets_enabled', false);
        // Desligada, a rota do visualizador também não existe (404, não 403).
        $this->actingAs($viewer)->get(route('mida.visual-assets.current'))->assertNotFound();
        $manager = $this->manager();
        $this->actingAs($manager)->get(route('admin.mida-assets.index'))->assertNotFound();
        $this->actingAs($manager)->get(route('admin.mida-assets.preview', 1))->assertNotFound();
    }

    public function test_draft_bytes_do_not_leak_to_mida_viewers(): void
    {
        config()->set('services.mida.enabled', true);
        Role::findOrCreate('CEO', 'web');
        $viewer = User::factory()->create();
        $viewer->assignRole('CEO');
        $manager = $this->manager();
        $id = $this->release($manager);
        $asset = json_decode(DB::table('mida_visual_releases')->find($id)->bust, true);
        $url = route('mida.visual-assets.file', ['release' => $id, 'slot' => 'bust', 'hash' => $asset['hash']]);

        $this->actingAs($viewer)->get($url)->assertNotFound();
        $this->actingAs($manager)->get($url)->assertForbidden();
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $id), ['expected_revision' => 0])->assertRedirect();
        $this->actingAs($viewer)->get($url)->assertOk();
    }

    public function test_repeated_requests_reuse_the_hash_verdict_until_the_file_changes(): void
    {
        config()->set('services.mida.enabled', true);
        Role::findOrCreate('CEO', 'web');
        $viewer = User::factory()->create();
        $viewer->assignRole('CEO');
        $manager = $this->manager();
        $id = $this->release($manager);
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $id), ['expected_revision' => 0])->assertRedirect();
        $asset = json_decode(DB::table('mida_visual_releases')->find($id)->bust, true);
        $file = route('mida.visual-assets.file', ['release' => $id, 'slot' => 'bust', 'hash' => $asset['hash']]);

        // Âncora: sem veredicto guardado, o primeiro pedido hasheia bust + full
        // e devolve os URLs da release ativa.
        \Illuminate\Support\Facades\Cache::flush();
        MidaVisualAssets::$hashedFiles = 0;
        $this->actingAs($viewer)->get(route('mida.visual-assets.current'))->assertOk()
            ->assertJsonPath('bust', parse_url($file, PHP_URL_PATH));
        $this->assertSame(2, MidaVisualAssets::$hashedFiles);

        // Pedidos seguintes (widget, página inteira, o próprio ficheiro) não
        // voltam a hashear enquanto o ficheiro no disco não mudar.
        $this->actingAs($viewer)->get(route('mida.visual-assets.current'))->assertOk()->assertJsonPath('bust', parse_url($file, PHP_URL_PATH));
        $this->actingAs($viewer)->get(route('homepage'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('midaVisualAssets.bust', parse_url($file, PHP_URL_PATH)));
        $this->actingAs($viewer)->get($file)->assertOk();
        $this->assertSame(2, MidaVisualAssets::$hashedFiles);

        // O ficheiro muda: o pedido seguinte hasheia outra vez e recusa-o.
        Storage::disk('private')->put($asset['path'], 'changed');
        $this->actingAs($viewer)->get(route('mida.visual-assets.current'))->assertOk()->assertExactJson([]);
        $this->assertSame(3, MidaVisualAssets::$hashedFiles);
    }

    public function test_changed_bytes_fall_back_without_reusing_an_immutable_url(): void
    {
        config()->set('services.mida.enabled', true);
        Role::findOrCreate('CEO', 'web');
        $viewer = User::factory()->create();
        $viewer->assignRole('CEO');
        $manager = $this->manager();
        $id = $this->release($manager);
        $asset = json_decode(DB::table('mida_visual_releases')->find($id)->bust, true);
        $url = route('mida.visual-assets.file', ['release' => $id, 'slot' => 'bust', 'hash' => $asset['hash']]);
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $id), ['expected_revision' => 0])->assertRedirect();
        Storage::disk('private')->put($asset['path'], 'changed');

        $this->assertNull(MidaVisualAssets::activeUrls());
        $this->actingAs($viewer)->get($url)->assertNotFound();
    }

    public function test_missing_files_error_names_the_slot_and_the_reason(): void
    {
        // LF-1887: the log used to say only "missing files" + release id, so a
        // transient failure on DEV could not be told apart (gone, unreadable,
        // bytes changed) once the container was replaced.
        $manager = $this->manager();
        $id = $this->release($manager);
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $id), ['expected_revision' => 0])->assertRedirect();
        $release = DB::table('mida_visual_releases')->find($id);
        $bust = json_decode($release->bust, true);
        $full = json_decode($release->full, true);
        $this->assertNull(MidaVisualAssets::filesProblem($release));

        Storage::disk('private')->put($full['path'], 'changed');
        $problem = MidaVisualAssets::filesProblem($release);
        $this->assertSame('full', $problem['slot']);
        $this->assertSame('hash_mismatch', $problem['reason']);
        $this->assertSame($full['path'], $problem['path']);
        // The verdict is cached for this exact file: the next request says so.
        $this->assertSame('hash_mismatch_cached', MidaVisualAssets::filesProblem($release, false)['reason']);

        Storage::disk('private')->delete($bust['path']);
        $this->assertSame(
            ['slot' => 'bust', 'reason' => 'not_found', 'path' => $bust['path'], 'owner' => null, 'perms' => null],
            MidaVisualAssets::filesProblem($release),
        );

        Log::spy();
        $this->assertNull(MidaVisualAssets::activeUrls());
        Log::shouldHaveReceived('error')->once()->with('MIDA visual active release has missing files', \Mockery::on(
            fn (array $context) => $context['release_id'] === $id && $context['slot'] === 'bust' && $context['reason'] === 'not_found'
        ));
    }

    public function test_an_unreadable_file_is_reported_as_unreadable_not_as_an_exception(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads a 0000 file anyway');
        }
        $manager = $this->manager();
        $id = $this->release($manager);
        $release = DB::table('mida_visual_releases')->find($id);
        $bust = json_decode($release->bust, true);
        $absolute = Storage::disk('private')->path($bust['path']);
        chmod($absolute, 0000);
        try {
            $problem = MidaVisualAssets::filesProblem($release);
            $this->assertSame('bust', $problem['slot']);
            $this->assertSame('unreadable', $problem['reason']);
            $this->assertSame('0000', $problem['perms']);
        } finally {
            chmod($absolute, 0644);
        }
    }

    public function test_environment_and_scene_are_private_until_activation_and_reusable_explicitly(): void
    {
        config()->set('services.mida.enabled', true);
        Role::findOrCreate('MarketingDirector', 'web');
        $viewer = User::factory()->create();
        $viewer->assignRole('MarketingDirector');
        $manager = $this->manager();
        $scene = array_replace(MidaVisualAssets::SCENE_DEFAULTS, [
            'camera_distance' => 4.5, 'camera_target_y' => 0.95, 'light_intensity' => 1.2,
            'model_scale' => 0.9, 'avatar_x' => 0.7, 'avatar_z' => -0.5,
            'environment_x' => -1.0, 'environment_scale' => 1.3,
        ]);

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Ambiente de teste', 'bust_glb' => $this->glb('bust'), 'full_glb' => $this->glb('full'),
            'environment_mode' => 'upload', 'environment_glb' => $this->officeGlb(),
            'scene_mode' => 'new', 'scene' => $scene,
        ])->assertRedirect();
        $first = (int) DB::table('mida_visual_releases')->max('id');
        $record = DB::table('mida_visual_releases')->find($first);
        $environment = MidaVisualAssets::environment($record);
        $preview = MidaVisualAssets::urls($record, true);
        $active = MidaVisualAssets::urls($record);

        $this->assertSame('office.glb', $environment['original_name']);
        $this->assertEquals($scene, MidaVisualAssets::sceneConfig($record));
        $this->assertNull(MidaVisualAssets::activeUrls());
        $this->actingAs($manager)->get(route('admin.mida-assets.preview', $first))
            ->assertInertia(fn (Assert $page) => $page->component('Admin/MidaVisualAssetPreview')
                ->where('assetUrls.environment', $preview['environment'])
                ->where('assetUrls.scene.avatar_x', 0.7));
        $this->actingAs($manager)->get($preview['environment'])->assertOk()->assertHeader('Content-Type', 'model/gltf-binary');
        $this->actingAs($viewer)->get($preview['environment'])->assertForbidden();
        $this->actingAs($viewer)->get($active['environment'])->assertNotFound();

        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $first), ['expected_revision' => 0])->assertRedirect();
        $this->assertSame($active, MidaVisualAssets::activeUrls());
        $this->actingAs($viewer)->get(route('mida.visual-assets.current'))
            ->assertJsonPath('environment', $active['environment'])
            ->assertJsonPath('scene.avatar_x', 0.7);
        $this->actingAs($viewer)->get($active['environment'])->assertOk();

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Só muda a nota', 'bust_source_release_id' => $first, 'full_source_release_id' => $first,
            'environment_mode' => 'reuse', 'environment_source_release_id' => $first,
            'scene_mode' => 'reuse', 'scene_source_release_id' => $first,
        ])->assertRedirect();
        $second = DB::table('mida_visual_releases')->orderByDesc('id')->first();
        $this->assertSame($environment['path'], MidaVisualAssets::environment($second)['path']);
        $this->assertSame($first, MidaVisualAssets::environment($second)['source_release_id']);
        $this->assertSame($first, MidaVisualAssets::sceneConfig($second)['source_release_id']);
        $this->assertEquals($scene, array_intersect_key(MidaVisualAssets::sceneConfig($second), $scene));
        $this->assertSame($first, (int) DB::table('mida_visual_active')->where('id', 1)->value('release_id'));

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Só muda o escritório', 'bust_source_release_id' => $first, 'full_source_release_id' => $first,
            'environment_mode' => 'upload', 'environment_glb' => $this->officeGlb(),
            'scene_mode' => 'reuse', 'scene_source_release_id' => $first,
        ])->assertRedirect();
        $third = DB::table('mida_visual_releases')->orderByDesc('id')->first();
        $this->assertNotSame($environment['path'], MidaVisualAssets::environment($third)['path']);
        $this->assertSame($first, MidaVisualAssets::sceneConfig($third)['source_release_id']);

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Só muda a cena', 'bust_source_release_id' => $first, 'full_source_release_id' => $first,
            'environment_mode' => 'reuse', 'environment_source_release_id' => $third->id,
            'scene_mode' => 'new', 'scene' => array_replace(MidaVisualAssets::SCENE_DEFAULTS, ['camera_distance' => 3.5, 'avatar_x' => 1]),
        ])->assertRedirect();
        $fourth = DB::table('mida_visual_releases')->orderByDesc('id')->first();
        $this->assertSame($third->id, MidaVisualAssets::environment($fourth)['source_release_id']);
        $this->assertSame(3.5, MidaVisualAssets::sceneConfig($fourth)['camera_distance']);

        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $fourth->id), ['expected_revision' => 1])->assertRedirect();
        $this->assertSame(3.5, MidaVisualAssets::activeUrls()['scene']['camera_distance']);
        $this->assertSame(MidaVisualAssets::urls($fourth)['environment'], MidaVisualAssets::activeUrls()['environment']);
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $first), ['expected_revision' => 2, 'reason' => 'Rollback do escritório'])->assertRedirect();
        $this->assertSame($active, MidaVisualAssets::activeUrls());
    }

    public function test_missing_environment_falls_back_without_disabling_active_avatar(): void
    {
        $manager = $this->manager();
        $old = $this->release($manager);
        $this->assertNull(MidaVisualAssets::urls(DB::table('mida_visual_releases')->find($old))['environment']);
        $this->assertSame(MidaVisualAssets::SCENE_DEFAULTS, MidaVisualAssets::sceneConfig(DB::table('mida_visual_releases')->find($old)));

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Escritório frágil', 'bust_source_release_id' => $old, 'full_source_release_id' => $old,
            'environment_mode' => 'upload', 'environment_glb' => $this->officeGlb(),
        ])->assertRedirect();
        $id = (int) DB::table('mida_visual_releases')->max('id');
        $record = DB::table('mida_visual_releases')->find($id);
        $environment = MidaVisualAssets::environment($record);
        $previewUrl = MidaVisualAssets::urls($record, true)['environment'];
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $id), ['expected_revision' => 0])->assertRedirect();
        Storage::disk('private')->put($environment['path'], 'alterado');

        $urls = MidaVisualAssets::activeUrls();
        $this->assertNotNull($urls['bust']);
        $this->assertNotNull($urls['full']);
        $this->assertNull($urls['environment']);
        $this->assertSame(MidaVisualAssets::SCENE_DEFAULTS, $urls['scene']);
        $this->actingAs($manager)->get($previewUrl)->assertNotFound();
        Storage::disk('private')->delete($environment['path']);
        $this->assertNull(MidaVisualAssets::activeUrls()['environment']);
    }

    public function test_invalid_environment_inputs_and_unauthorized_upload_are_rejected(): void
    {
        $manager = $this->manager();
        $base = ['note' => 'Inválido', 'bust_glb' => $this->glb('bust'), 'full_glb' => $this->glb('full')];
        $this->actingAs(User::factory()->create())->post(route('admin.mida-assets.store'), $base + [
            'environment_mode' => 'upload', 'environment_glb' => $this->officeGlb(),
        ])->assertForbidden();
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), $base + [
            'environment_mode' => 'upload', 'environment_glb' => UploadedFile::fake()->createWithContent('office.glb', 'not a GLB'),
        ])->assertSessionHasErrors('environment_glb');
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), $base + [
            'environment_mode' => 'upload', 'environment_glb' => UploadedFile::fake()->create('huge.glb', 65537),
        ])->assertSessionHasErrors('environment_glb');
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), $base + [
            'environment_mode' => 'upload', 'environment_glb' => new UploadedFile(public_path('mida/avatar/mida-full.glb'), 'office.gltf', 'model/gltf-binary', null, true),
        ])->assertSessionHasErrors('environment_glb');
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), $base + [
            'scene_mode' => 'new', 'scene' => array_replace(MidaVisualAssets::SCENE_DEFAULTS, ['camera_distance' => 99]),
        ])->assertSessionHasErrors('scene.camera_distance');
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), $base + [
            'scene_mode' => 'new', 'scene' => array_replace(MidaVisualAssets::SCENE_DEFAULTS, ['unexpected' => 1]),
        ])->assertSessionHasErrors('scene');
        $this->assertSame(0, DB::table('mida_visual_releases')->count());
    }

    public function test_inactive_scene_form_values_do_not_block_defaults_or_reuse(): void
    {
        $manager = $this->manager();
        $first = $this->release($manager);
        $assets = ['bust_source_release_id' => $first, 'full_source_release_id' => $first];

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), $assets + [
            'note' => 'Cena default', 'scene_mode' => 'default', 'scene' => ['camera_distance' => 'invalid'],
        ])->assertRedirect();
        $second = DB::table('mida_visual_releases')->orderByDesc('id')->first();
        $this->assertSame(MidaVisualAssets::SCENE_DEFAULTS, MidaVisualAssets::sceneConfig($second));

        $this->actingAs($manager)->post(route('admin.mida-assets.store'), $assets + [
            'note' => 'Cena reutilizada', 'scene_mode' => 'reuse', 'scene_source_release_id' => $second->id,
            'scene' => ['camera_distance' => 'invalid'],
        ])->assertRedirect();
        $third = DB::table('mida_visual_releases')->orderByDesc('id')->first();
        $this->assertSame($second->id, MidaVisualAssets::sceneConfig($third)['source_release_id']);
    }
}
