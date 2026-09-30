<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\MidaVisualAssets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class MidaVisualReleaseBootstrapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('services.mida.visual_assets_enabled', true);
        Storage::fake('private');
    }

    public function test_bootstrap_imports_the_current_models_and_activates_a_normal_release(): void
    {
        $this->artisan('mida:bootstrap-visual-release')->assertExitCode(0);

        $release = DB::table('mida_visual_releases')->sole();
        $this->assertSame('Assets visuais atuais da MIDA', $release->note);
        $this->assertNull($release->created_by);
        $this->assertNull($release->environment);
        $this->assertSame(MidaVisualAssets::SCENE_DEFAULTS, MidaVisualAssets::sceneConfig($release));

        foreach (['bust' => 'mida.glb', 'full' => 'mida-full.glb'] as $slot => $name) {
            $source = public_path('mida/avatar/'.$name);
            $asset = MidaVisualAssets::asset($release, $slot);
            $this->assertSame($name, $asset['original_name']);
            $this->assertSame((new File($source))->getMimeType(), $asset['mime']);
            $this->assertSame(filesize($source), $asset['size']);
            $this->assertSame(hash_file('sha256', $source), $asset['hash']);
            $this->assertStringStartsWith('mida-visual/', $asset['path']);
            $this->assertNotSame($source, Storage::disk('private')->path($asset['path']));
            $this->assertTrue(MidaVisualAssets::assetPresent($asset));
        }
        $this->assertCount(2, Storage::disk('private')->allFiles('mida-visual'));

        $active = DB::table('mida_visual_active')->where('id', 1)->first();
        $this->assertSame($release->id, $active->release_id);
        $this->assertSame(1, $active->revision);
        $event = DB::table('mida_visual_activation_events')->sole();
        $this->assertNull($event->from_release_id);
        $this->assertNull($event->actor_id);
        $this->assertSame($release->id, $event->to_release_id);
        $this->assertNotNull(MidaVisualAssets::activeUrls()['bust']);
        $this->assertNotNull(MidaVisualAssets::activeUrls()['full']);
        $this->assertNull(MidaVisualAssets::activeUrls()['environment']);

        $manager = User::factory()->create();
        Permission::findOrCreate('manage mida visual assets', 'web');
        $manager->givePermissionTo('manage mida visual assets');
        $this->actingAs($manager)->get(route('admin.mida-assets.index'))
            ->assertInertia(fn (Assert $page) => $page->component('Admin/MidaVisualAssets')
                ->where('activeReleaseId', $release->id)
                ->where('releases.0.note', 'Assets visuais atuais da MIDA')
                ->where('releases.0.creator_name', 'Sem utilizador registado'));
        $this->actingAs($manager)->get(route('admin.mida-assets.preview', $release->id))->assertOk();
    }

    public function test_repeating_the_bootstrap_changes_neither_release_assets_nor_revision(): void
    {
        $this->artisan('mida:bootstrap-visual-release')->assertExitCode(0);
        $release = DB::table('mida_visual_releases')->sole();
        $paths = [MidaVisualAssets::asset($release, 'bust')['path'], MidaVisualAssets::asset($release, 'full')['path']];

        $this->artisan('mida:bootstrap-visual-release')->assertExitCode(0);

        $this->assertSame(1, DB::table('mida_visual_releases')->count());
        $this->assertSame(1, DB::table('mida_visual_activation_events')->count());
        $this->assertSame(1, DB::table('mida_visual_active')->where('id', 1)->value('revision'));
        $this->assertEqualsCanonicalizing($paths, Storage::disk('private')->allFiles('mida-visual'));
    }

    public function test_an_existing_valid_release_and_active_state_are_untouched(): void
    {
        $this->artisan('mida:bootstrap-visual-release')->assertExitCode(0);
        DB::table('mida_visual_releases')->update(['note' => 'Release já existente']);
        DB::table('mida_visual_active')->where('id', 1)->update(['revision' => 7]);

        $this->artisan('mida:bootstrap-visual-release')->assertExitCode(0);

        $this->assertSame('Release já existente', DB::table('mida_visual_releases')->sole()->note);
        $this->assertSame(7, DB::table('mida_visual_active')->where('id', 1)->value('revision'));
        $this->assertSame(1, DB::table('mida_visual_activation_events')->count());
        $this->assertCount(2, Storage::disk('private')->allFiles('mida-visual'));
    }

    public function test_missing_full_model_fails_without_a_partial_release_or_import(): void
    {
        $originalPublicPath = public_path();
        Storage::fake('bootstrap-source');
        Storage::disk('bootstrap-source')->put('mida/avatar/mida.glb', file_get_contents(public_path('mida/avatar/mida.glb')));
        $this->app->usePublicPath(Storage::disk('bootstrap-source')->path(''));

        try {
            $this->artisan('mida:bootstrap-visual-release')->assertExitCode(1);
        } finally {
            $this->app->usePublicPath($originalPublicPath);
        }

        $this->assertSame(0, DB::table('mida_visual_releases')->count());
        $this->assertSame(0, DB::table('mida_visual_activation_events')->count());
        $this->assertNull(DB::table('mida_visual_active')->where('id', 1)->value('release_id'));
        $this->assertSame(0, DB::table('mida_visual_active')->where('id', 1)->value('revision'));
        $this->assertSame([], Storage::disk('private')->allFiles('mida-visual'));
    }
}
