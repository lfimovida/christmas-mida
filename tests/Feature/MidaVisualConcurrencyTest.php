<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

#[Group('migrations')]
class MidaVisualConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_one_activation_wins_when_revision_is_shared(): void
    {
        // DDL/migrations and RefreshDatabase use a transaction; child processes
        // must see committed fixtures on their separate MySQL connections.
        while (DB::connection()->transactionLevel() > 0) {
            DB::rollBack();
        }
        RefreshDatabaseState::$migrated = false;
        config()->set('services.mida.visual_assets_enabled', true);
        Storage::fake('private');
        $root = Storage::disk('private')->path('');
        $actor = User::factory()->create();
        $this->grant($actor);

        $this->assertSame(0, Artisan::call('mida:bootstrap-visual-release'));

        $asset = $this->asset('race');
        $base = [
            'note' => 'race', 'created_by' => $actor->id,
            'bust' => json_encode($asset, JSON_THROW_ON_ERROR),
            'full' => json_encode($asset, JSON_THROW_ON_ERROR),
            'environment' => null, 'scene_config' => null,
            'created_at' => now(),
        ];
        $first = DB::table('mida_visual_releases')->insertGetId($base);
        $second = DB::table('mida_visual_releases')->insertGetId(array_merge($base, ['note' => 'race second']));
        $initial = DB::table('mida_visual_releases')->orderBy('id')->first();

        $gate = tempnam(sys_get_temp_dir(), 'lf1437-gate-');
        unlink($gate);
        $workers = [];
        try {
            foreach ([$first, $second] as $index => $release) {
                $ready = $gate.'.ready'.$index;
                $db = DB::connection()->getConfig();
                $process = new Process([PHP_BINARY, '-d', 'memory_limit=512M', base_path('tests/Support/midaVisualActivationWorker.php'), 'activate', $root, (string) $actor->id, (string) $release, $gate, $ready], base_path(), array_filter([
                    'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'test_lf_seguros', 'DB_URL' => '',
                    'DB_HOST' => $db['host'] ?? null, 'DB_PORT' => (string) ($db['port'] ?? 3306),
                    'DB_USERNAME' => $db['username'] ?? null, 'DB_PASSWORD' => $db['password'] ?? null,
                ], fn ($value) => $value !== null));
                $process->start();
                $workers[] = [$process, $ready];
            }
            $deadline = microtime(true) + 40;
            while ((! is_file($workers[0][1]) || ! is_file($workers[1][1])) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertTrue(is_file($workers[0][1]) && is_file($workers[1][1]), 'Workers did not reach the row lock');
            file_put_contents($gate, 'go');
            foreach ($workers as [$process]) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
            }
            $responses = array_map(fn ($worker) => json_decode(trim($worker[0]->getOutput()), true, flags: JSON_THROW_ON_ERROR), $workers);

            $this->assertCount(1, array_filter($responses, fn ($response) => $response['status'] === 302));
            $this->assertCount(1, array_filter($responses, fn ($response) => $response['status'] === 422));
            $conflict = array_values(array_filter($responses, fn ($response) => $response['status'] === 422))[0];
            $this->assertArrayHasKey('expected_revision', $conflict['errors']);
            $this->assertSame(2, (int) DB::table('mida_visual_active')->value('revision'));
            $this->assertSame(1, DB::table('mida_visual_active')->whereIn('release_id', [$first, $second])->count());
            $this->assertSame(2, DB::table('mida_visual_activation_events')->count());
            $winner = DB::table('mida_visual_activation_events')->where('to_release_id', '!=', $initial->id)->first();
            $this->assertNotNull($winner);
            $this->assertSame($actor->id, (int) $winner->actor_id);
            $this->assertSame($initial->id, (int) $winner->from_release_id);
            $success = array_values(array_filter($responses, fn ($response) => $response['status'] === 302))[0];
            $this->assertSame($success['release'], (int) $winner->to_release_id);
            $this->assertSame($success['release'], (int) DB::table('mida_visual_active')->value('release_id'));
            $this->assertNotNull($winner->created_at);
        } finally {
            @unlink($gate);
            foreach ($workers as [$process, $ready]) {
                if ($process->isRunning()) {
                    $process->stop();
                }
                @unlink($ready);
            }
        }
    }

    private function grant(User $user): void
    {
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('manage mida visual assets', 'web');
        $user->givePermissionTo($permission);
    }

    private function asset(string $name): array
    {
        $source = public_path('mida/avatar/mida.glb');
        $path = 'mida-visual/'.$name.'.glb';
        Storage::disk('private')->put($path, file_get_contents($source));

        return ['path' => $path, 'hash' => hash_file('sha256', Storage::disk('private')->path($path)), 'size' => filesize($source), 'mime' => 'model/gltf-binary', 'original_name' => $name.'.glb'];
    }
}
