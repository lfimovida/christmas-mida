<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class MidaVisualPaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config()->set('services.mida.visual_assets_enabled', true);
    }

    private function manager(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('manage mida visual assets', 'web'));

        return $user;
    }

    private function release(int $id, bool $environment = false): void
    {
        DB::table('mida_visual_releases')->insert([
            'id' => $id,
            'note' => "Release {$id}",
            'bust' => json_encode(['path' => "mida/{$id}/bust.glb", 'hash' => str_repeat('a', 64), 'original_name' => 'bust.glb']),
            'full' => json_encode(['path' => "mida/{$id}/full.glb", 'hash' => str_repeat('b', 64), 'original_name' => 'full.glb']),
            'environment' => $environment ? json_encode(['path' => "mida/{$id}/office.glb", 'hash' => str_repeat('c', 64), 'original_name' => 'office.glb']) : null,
            'scene_config' => null,
            'created_at' => now()->subMinutes(100 - $id),
        ]);
    }

    public function test_index_bounds_and_orders_both_lists_independently(): void
    {
        $manager = $this->manager();
        foreach (range(1, 100) as $id) {
            $this->release($id, $id % 2 === 0);
            DB::table('mida_visual_activation_events')->insert(['to_release_id' => $id, 'reason' => "Event {$id}"]);
        }

        $this->actingAs($manager)->get(route('admin.mida-assets.index', ['releases_page' => 2, 'events_page' => 1]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('releases', fn ($rows) => count($rows) === 25 && $rows[0]['id'] === 75)
                ->where('events', fn ($rows) => count($rows) === 25 && $rows[0]['to_release_id'] === 100)
                ->where('releasesPagination.current_page', 2)
                ->where('eventsPagination.current_page', 1)
                ->where('eventsPagination.next_page_url', fn ($url) => str_contains($url, 'releases_page=2'))
                ->where('releasesPagination.next_page_url', fn ($url) => str_contains($url, 'events_page=1'))
            );
    }

    public function test_release_options_are_bounded_searchable_and_preserve_selected_ids(): void
    {
        $manager = $this->manager();
        foreach (range(1, 100) as $id) {
            $this->release($id, $id === 3);
        }
        DB::table('mida_visual_releases')->where('id', 2)->update(['deleted_at' => now()]);

        $this->actingAs($manager)->getJson(route('admin.mida-assets.release-options', ['q' => '3', 'selected' => '2,3']))
            ->assertOk()
            ->assertJsonCount(1, 'options')
            ->assertJsonPath('options.0.id', 3)
            ->assertJsonPath('options.0.environment.original_name', 'office.glb')
            ->assertJsonMissing(['id' => 2]);

        $this->actingAs($manager)->getJson(route('admin.mida-assets.release-options'))
            ->assertOk()->assertJsonCount(25, 'options');
        $this->getJson(route('admin.mida-assets.release-options', ['q' => '99', 'selected' => '3']))
            ->assertOk()->assertJsonCount(2, 'options')->assertJsonPath('options.0.id', 3)->assertJsonPath('options.1.id', 99);
        $this->getJson(route('admin.mida-assets.release-options', ['q' => '3']))
            ->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.id', 3);
        $this->getJson(route('admin.mida-assets.release-options', ['q' => 'Release 99']))
            ->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.id', 99);
        $this->getJson(route('admin.mida-assets.release-options', ['q' => ['unexpected']]))->assertUnprocessable();
    }

    public function test_release_options_require_management_permission(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson(route('admin.mida-assets.release-options'))
            ->assertForbidden();
    }

    public function test_an_asset_outside_the_current_page_can_still_be_reused(): void
    {
        Storage::fake('private');
        $this->artisan('mida:bootstrap-visual-release')->assertExitCode(0);
        $initial = DB::table('mida_visual_releases')->sole();
        foreach (range(1, 99) as $offset) {
            $this->release($initial->id + $offset);
        }
        $manager = $this->manager();
        $this->actingAs($manager)->getJson(route('admin.mida-assets.release-options', ['q' => (string) $initial->id]))
            ->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.id', $initial->id);
        $this->post(route('admin.mida-assets.store'), [
            'note' => 'Reuse outside page', 'bust_source_release_id' => $initial->id, 'full_source_release_id' => $initial->id,
        ])->assertRedirect();
        $latest = DB::table('mida_visual_releases')->orderByDesc('id')->first();
        $this->assertGreaterThan($initial->id, $latest->id);
        foreach (['bust', 'full'] as $slot) {
            $original = json_decode($initial->{$slot}, true);
            $reused = json_decode($latest->{$slot}, true);
            $this->assertSame($original['path'], $reused['path']);
            $this->assertSame($original['hash'], $reused['hash']);
            $this->assertSame($initial->id, $reused['source_release_id']);
        }
    }
}
