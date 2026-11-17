<?php

namespace Tests\Unit;

use App\Console\Commands\PruneMidaPrivateHistory;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MidaRetentionActivationTest extends TestCase
{
    use \Tests\Concerns\ControlsMidaRetentionEnvironment;

    protected function tearDown(): void
    {
        $this->restoreRetentionPurgeEnvironment();
        parent::tearDown();
    }

    public static function flags(): array
    {
        return [[null, true, false], ['', true, false], ['false', true, false], ['(false)', true, false],
            ['0', true, false], ['off', true, false], ['FALSE', true, false], [' true ', true, false],
            ['true', false, false], ['true', null, false], ['true', 'true', false], ['true', true, true]];
    }

    #[DataProvider('flags')]
    public function test_scheduler_and_direct_command_require_explicit_concordant_flags(?string $runtime, mixed $configured, bool $enabled): void
    {
        $this->setRetentionPurgeEnvironment($runtime);
        config(['services.mida.retention_purge_enabled' => $configured]);
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'mida:prune-private-history'));
        $this->assertSame($enabled, PruneMidaPrivateHistory::purgeEnabled());
        $this->assertSame($enabled, $event->filtersPass($this->app));
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->onOneServer);
        if (! $enabled) {
            // No database is needed: this must refuse before schema/read/write.
            $this->artisan('mida:prune-private-history')->expectsOutputToContain('Nothing deleted.')->assertFailed();
        }
    }

    public function test_configuration_default_is_off(): void
    {
        $this->setRetentionPurgeEnvironment(null);
        $services = require config_path('services.php');
        $this->assertFalse($services['mida']['retention_purge_enabled']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true, 'false', false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, '', false])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, 'true', false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, 'true', true])]
    public function test_real_cached_boot_cannot_override_runtime_switch(bool $cached, string $runtime, bool $enabled): void
    {
        $cache = tempnam(app()->bootstrapPath('cache'), 'mida-retention-cache-');
        $config = config()->all();
        $config['services']['mida']['retention_purge_enabled'] = $cached;
        file_put_contents($cache, '<?php return '.var_export($config, true).';');
        try {
            $code = <<<'PHP'
            $base = getenv('APP_BASE_PATH');
            $loader = require $base.'/vendor/autoload.php';
            $loader->setPsr4('App\\', $base.'/app');
            foreach ($loader->getClassMap() as $class => $path) {
                if (str_starts_with($class, 'App\\')) {
                    $local = $base.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
                    if (is_file($local)) $loader->addClassMap([$class => $local]);
                }
            }
            $app = require $base.'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            $event = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'mida:prune-private-history'));
            echo json_encode([$app->configurationIsCached(), App\Console\Commands\PruneMidaPrivateHistory::purgeEnabled(), $event->filtersPass($app)]);
            PHP;
            $process = new Process([PHP_BINARY, '-r', $code], base_path(), [
                'APP_ENV' => 'testing', 'APP_BASE_PATH' => base_path(), 'APP_CONFIG_CACHE' => 'bootstrap/cache/'.basename($cache),
                'MIDA_RETENTION_PURGE_ENABLED' => $runtime,
            ]);
            $this->assertSame(0, $process->run(), $process->getErrorOutput());
            $this->assertSame([true, $enabled, $enabled], json_decode($process->getOutput(), true));
        } finally {
            unlink($cache);
        }
    }
}
