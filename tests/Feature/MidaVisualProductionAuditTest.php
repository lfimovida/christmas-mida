<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MidaVisualProductionAuditTest extends TestCase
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

    private function glb(string $slot = 'bust'): UploadedFile
    {
        $name = $slot === 'full' ? 'mida-full.glb' : 'mida.glb';

        return new UploadedFile(public_path("mida/avatar/{$name}"), $name, 'model/gltf-binary', null, true);
    }

    private function release(User $user): int
    {
        $this->actingAs($user)->post(route('admin.mida-assets.store'), [
            'note' => 'Audit release', 'bust_glb' => $this->glb(), 'full_glb' => $this->glb('full'),
        ])->assertRedirect();

        return (int) DB::table('mida_visual_releases')->max('id');
    }

    private function sourceWithMissing(string $missing): string
    {
        $source = storage_path('framework/testing/disks/bootstrap-source-'.uniqid());
        @mkdir($source.'/mida/avatar', 0777, true);
        foreach (['bust' => 'mida.glb', 'full' => 'mida-full.glb'] as $slot => $name) {
            if ($slot !== $missing) {
                copy(public_path('mida/avatar/'.$name), $source.'/mida/avatar/'.$name);
            }
        }

        return $source;
    }

    public function test_bootstrap_rejects_an_invalid_bust_without_state(): void
    {
        $original = public_path();
        $source = $this->sourceWithMissing('bust');
        file_put_contents($source.'/mida/avatar/mida.glb', 'not a GLB');
        $this->app->usePublicPath($source);
        try {
            $this->artisan('mida:bootstrap-visual-release')->assertExitCode(1);
        } finally {
            $this->app->usePublicPath($original);
        }
        $this->assertSame(0, DB::table('mida_visual_releases')->count());
        $this->assertSame(0, DB::table('mida_visual_activation_events')->count());
        $this->assertSame(0, DB::table('mida_visual_active')->where('id', 1)->value('revision'));
        $this->assertSame([], Storage::disk('private')->allFiles('mida-visual'));
    }

    public function test_bootstrap_rejects_a_missing_bust_without_state(): void
    {
        $original = public_path();
        $source = $this->sourceWithMissing('bust');
        $this->app->usePublicPath($source);
        try {
            $this->artisan('mida:bootstrap-visual-release')->assertExitCode(1);
        } finally {
            $this->app->usePublicPath($original);
        }
        $this->assertSame(0, DB::table('mida_visual_releases')->count());
        $this->assertSame([], Storage::disk('private')->allFiles('mida-visual'));
    }

    public function test_bootstrap_rejects_an_invalid_full_after_valid_bust_without_state(): void
    {
        $original = public_path();
        $source = $this->sourceWithMissing('full');
        file_put_contents($source.'/mida/avatar/mida-full.glb', 'not a GLB');
        $this->app->usePublicPath($source);
        try {
            $this->artisan('mida:bootstrap-visual-release')->assertExitCode(1);
        } finally {
            $this->app->usePublicPath($original);
        }
        $this->assertSame(0, DB::table('mida_visual_releases')->count());
        $this->assertSame([], Storage::disk('private')->allFiles('mida-visual'));
    }

    public function test_second_asset_storage_failure_cleans_first_and_writes_nothing(): void
    {
        $user = $this->manager();
        $real = Storage::disk('private');
        $disk = Mockery::mock($real)->makePartial();
        $calls = 0;
        $disk->shouldReceive('putFileAs')->twice()->andReturnUsing(function ($path, $file, $name) use (&$calls, $real) {
            return ++$calls === 1 ? $real->putFileAs($path, $file, $name) : false;
        });
        Storage::shouldReceive('disk')->with('private')->andReturn($disk);

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($user)->post(route('admin.mida-assets.store'), [
                'note' => 'Storage failure', 'bust_glb' => $this->glb(), 'full_glb' => $this->glb('full'),
            ]);
            $this->fail('Expected the second storage write to fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Não foi possível guardar o GLB no storage privado.', $e->getMessage());
        }
        $this->assertSame([], $real->allFiles('mida-visual'));
        $this->assertSame(0, DB::table('mida_visual_releases')->count());
        $this->assertSame(0, DB::table('mida_visual_activation_events')->count());
        $this->assertSame(0, DB::table('mida_visual_active')->where('id', 1)->value('revision'));
    }

    public function test_bootstrap_second_put_file_as_failure_cleans_first_and_writes_nothing(): void
    {
        $real = Storage::disk('private');
        $disk = Mockery::mock($real)->makePartial();
        $calls = 0;
        $disk->shouldReceive('putFileAs')->twice()->andReturnUsing(function ($path, $file, $name) use (&$calls, $real) {
            return ++$calls === 1 ? $real->putFileAs($path, $file, $name) : false;
        });
        Storage::shouldReceive('disk')->with('private')->andReturn($disk);

        $this->artisan('mida:bootstrap-visual-release')->assertExitCode(1);
        $this->assertSame([], $real->allFiles('mida-visual'));
        $this->assertSame(0, DB::table('mida_visual_releases')->count());
        $this->assertSame(0, DB::table('mida_visual_activation_events')->count());
        $this->assertSame(0, DB::table('mida_visual_active')->where('id', 1)->value('revision'));
        $this->assertNull(DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
    }

    public function test_unauthorized_user_gets_403_for_management_and_current_endpoints(): void
    {
        $manager = $this->manager();
        $release = $this->release($manager);
        $user = User::factory()->create();
        $this->actingAs($manager)->post(route('admin.mida-assets.store'), [
            'note' => 'Environment', 'bust_glb' => $this->glb(), 'full_glb' => $this->glb('full'),
            'environment_mode' => 'upload', 'environment_glb' => $this->glb('full'),
        ])->assertRedirect();
        $environmentRelease = (int) DB::table('mida_visual_releases')->max('id');
        $environmentHash = json_decode(DB::table('mida_visual_releases')->find($environmentRelease)->environment, true)['hash'];
        $routes = [
            ['get', route('admin.mida-assets.index')],
            ['get', route('admin.mida-assets.preview', $release)],
            ['post', route('admin.mida-assets.store')],
            ['post', route('admin.mida-assets.activate', $release)],
            ['delete', route('admin.mida-assets.destroy', $release)],
            ['get', route('mida.visual-assets.current')],
            ['get', route('admin.mida-assets.environment', [$environmentRelease, $environmentHash])],
        ];
        foreach ($routes as [$method, $url]) {
            $this->actingAs($user)->call($method, $url, $method === 'post' ? ['expected_revision' => 0] : [])->assertForbidden();
        }
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $release), ['expected_revision' => 0])->assertRedirect();
        $this->actingAs($user)->post(route('admin.mida-assets.activate', $release), ['expected_revision' => 1])->assertForbidden();
        $this->actingAs($user)->get(route('admin.mida-assets.environment', [$environmentRelease, $environmentHash]))->assertForbidden();
        $this->actingAs($manager)->post(route('admin.mida-assets.activate', $environmentRelease), ['expected_revision' => 1])->assertRedirect();
        $this->actingAs($user)->get(route('mida.visual-assets.environment', [$environmentRelease, $environmentHash]))->assertForbidden();
    }

    public function test_bootstrap_history_failure_rolls_back_database_and_files(): void
    {
        $inject = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$inject) {
            if ($inject && str_starts_with(strtolower($query), 'insert') && str_contains($query, 'mida_visual_activation_events')) {
                $inject = false;
                throw new \RuntimeException('Injected history failure');
            }
        });

        $this->artisan('mida:bootstrap-visual-release')->assertExitCode(1);
        $this->assertFalse($inject);
        $this->assertSame(0, DB::table('mida_visual_releases')->count());
        $this->assertSame(0, DB::table('mida_visual_activation_events')->count());
        $this->assertSame(0, DB::table('mida_visual_active')->where('id', 1)->value('revision'));
        $this->assertNull(DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
        $this->assertSame([], Storage::disk('private')->allFiles('mida-visual'));
    }

    public function test_deleted_creator_and_actor_do_not_break_history_or_active_release(): void
    {
        $actor = $this->manager();
        $release = $this->release($actor);
        $this->actingAs($actor)->post(route('admin.mida-assets.activate', $release), ['expected_revision' => 0])->assertRedirect();
        $actorId = $actor->id;
        $actor->delete();

        $replacement = $this->manager();
        $this->actingAs($replacement)->get(route('admin.mida-assets.index'))->assertOk();
        $this->get(route('admin.mida-assets.preview', $release))->assertOk();
        $this->delete(route('admin.mida-assets.destroy', $release))->assertSessionHasErrors('release');
        $this->assertSame($actorId, DB::table('mida_visual_releases')->where('id', $release)->value('created_by'));
        $this->assertSame($actorId, DB::table('mida_visual_activation_events')->value('actor_id'));
        $this->assertSame($release, DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
    }

    public function test_preview_is_visual_only_and_does_not_write_mida_state(): void
    {
        $manager = $this->manager();
        config()->set('services.mida.enabled', true);
        config()->set('services.mida.avatar_roles', '3D Designer');
        $manager->assignRole(Role::findOrCreate('3D Designer', 'web'));
        $release = $this->release($manager);
        $before = [];
        foreach (['mida_conversations', 'mida_messages', 'mida_memories', 'mida_message_proposals', 'mida_visual_activation_events'] as $table) {
            $before[$table] = Schema::hasTable($table) ? DB::table($table)->count() : null;
        }
        $this->actingAs($manager)->get(route('admin.mida-assets.preview', $release))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('suppressMidaMount', true)->where('midaVisualAssets', null));
        foreach ($before as $table => $count) {
            if ($count !== null) {
                $this->assertSame($count, DB::table($table)->count(), $table);
            }
        }
        $this->assertNull(DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
        $this->get(route('admin.mida-assets.index'))->assertInertia(fn (Assert $page) => $page->where('suppressMidaMount', false));
    }

    public function test_activation_and_rollback_record_actor_revision_and_timestamps(): void
    {
        $actor = $this->manager();
        $a = $this->release($actor);
        $b = $this->release($actor);
        $this->actingAs($actor)->post(route('admin.mida-assets.activate', $a), ['expected_revision' => 0])->assertRedirect();
        $this->actingAs($actor)->post(route('admin.mida-assets.activate', $b), ['expected_revision' => 1])->assertRedirect();
        $this->actingAs($actor)->post(route('admin.mida-assets.activate', $a), ['expected_revision' => 2, 'reason' => 'rollback'])->assertRedirect();
        $events = DB::table('mida_visual_activation_events')->orderBy('id')->get();
        $this->assertSame([$a, $b, $a], $events->pluck('to_release_id')->all());
        $this->assertSame([$actor->id, $actor->id, $actor->id], $events->pluck('actor_id')->all());
        $this->assertTrue($events->every(fn ($event) => $event->created_at !== null));
        $this->assertSame(3, (int) DB::table('mida_visual_active')->where('id', 1)->value('revision'));
        $this->assertSame($a, (int) DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
    }

    public function test_new_requests_detect_same_size_and_mtime_corruption(): void
    {
        Storage::disk('private')->put('mida-visual/check.glb', 'abcdef');
        $asset = ['path' => 'mida-visual/check.glb', 'hash' => hash('sha256', 'abcdef')];
        $path = Storage::disk('private')->path($asset['path']);
        $mtime = filemtime($path);
        $this->app->instance('request', Request::create('/first'));
        $this->assertTrue(\App\Support\MidaVisualAssets::assetPresent($asset, false));
        $this->assertTrue(\App\Support\MidaVisualAssets::assetPresent($asset, false));
        // O veredicto guardado entre pedidos está ligado ao ctime, que o stat()
        // dá ao segundo: a escrita tem de cair num segundo seguinte.
        sleep(1);
        file_put_contents($path, 'xbcdef');
        touch($path, $mtime);
        clearstatcache(true, $path);
        $this->assertSame(6, filesize($path));
        $this->assertSame($mtime, filemtime($path));
        $this->app->instance('request', Request::create('/next'));
        $this->assertFalse(\App\Support\MidaVisualAssets::assetPresent($asset, false));
    }

    public function test_sensitive_operations_bypass_request_verification_cache(): void
    {
        Storage::disk('private')->put('mida-visual/check.glb', 'abcdef');
        $asset = ['path' => 'mida-visual/check.glb', 'hash' => hash('sha256', 'abcdef')];
        $path = Storage::disk('private')->path($asset['path']);
        $mtime = filemtime($path);
        $this->assertTrue(\App\Support\MidaVisualAssets::assetPresent($asset, false));
        file_put_contents($path, 'xbcdef');
        touch($path, $mtime);
        $this->assertFalse(\App\Support\MidaVisualAssets::assetPresent($asset));
    }
}
