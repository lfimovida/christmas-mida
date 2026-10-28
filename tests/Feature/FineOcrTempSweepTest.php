<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * #691 F5: the OCR/FINE temp directories are swept by their own hourly
 * command, not only when a later OCR run happens to call FineOcr::sweepStale().
 */
class FineOcrTempSweepTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = sys_get_temp_dir().'/fine_sweep_test_'.bin2hex(random_bytes(6));
        mkdir($this->base, 0700);
        config(['services.fine.ocr_tmp_dir' => $this->base]);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->base.'/*/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->base.'/*', GLOB_ONLYDIR) ?: [] as $dir) {
            @rmdir($dir);
        }
        @rmdir($this->base);
        parent::tearDown();
    }

    private function dir(string $name, int $ageSeconds): string
    {
        $dir = $this->base.'/'.$name;
        mkdir($dir, 0700);
        file_put_contents($dir.'/page-1.png', 'synthetic');
        file_put_contents($dir.'/.hidden', 'synthetic');
        touch($dir, time() - $ageSeconds);

        return $dir;
    }

    public function test_the_command_removes_only_stale_ocr_and_vision_directories(): void
    {
        $staleOcr = $this->dir('fine_ocrrun_stale', 2 * 3600);
        $staleVision = $this->dir('fine_vision_stale', 2 * 3600);
        $fresh = $this->dir('fine_vision_fresh', 60);
        $unrelated = $this->dir('something_else', 5 * 3600);

        $this->artisan('fine:sweep-ocr-temp')
            // Not an exact count: the sweep also covers sys_get_temp_dir().
            ->expectsOutputToContain('stale OCR temp')
            ->assertSuccessful();

        $this->assertDirectoryDoesNotExist($staleOcr);
        $this->assertDirectoryDoesNotExist($staleVision);
        $this->assertDirectoryExists($fresh, 'a run still in progress keeps its pages');
        $this->assertDirectoryExists($unrelated);
    }

    public function test_the_sweep_is_scheduled_hourly_without_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'fine:sweep-ocr-temp'));

        $this->assertCount(1, $events, 'fine:sweep-ocr-temp must be scheduled exactly once');
        $event = $events->first();
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
