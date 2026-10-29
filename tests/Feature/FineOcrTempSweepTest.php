<?php

namespace Tests\Feature;

use App\Services\CitizenCard\CitizenCardExtractionService;
use App\Services\Fine\FineOcr;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * #691 F5: the OCR/FINE/CC temp directories live in ONE directory on the
 * storage volume (shared by the app and scheduler containers) and are swept by
 * their own hourly command, not only when a later OCR run calls sweepStale().
 *
 * Every test works in its own directory under storage/framework/testing (set
 * through services.fine.ocr_tmp_dir); none touches the system temp dir.
 */
class FineOcrTempSweepTest extends TestCase
{
    private string $base;

    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();
        $root = storage_path('framework/testing');
        if (! is_dir($root)) {
            mkdir($root, 0700, true);
        }
        $this->base = $root.'/ocr-sweep-'.bin2hex(random_bytes(6));
        $this->outside = $root.'/ocr-sweep-outside-'.bin2hex(random_bytes(6));
        mkdir($this->base, 0700);
        mkdir($this->outside, 0700);
        config(['services.fine.ocr_tmp_dir' => $this->base]);
    }

    protected function tearDown(): void
    {
        self::remove($this->base);
        self::remove($this->outside);
        parent::tearDown();
    }

    /** Recursive delete that never follows a symlink. */
    private static function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (glob($path.'/{,.}[!.]*', GLOB_BRACE) ?: [] as $entry) {
            self::remove($entry);
        }
        @rmdir($path);
    }

    /** Where the OCR works: <base>/lf-ocr. */
    private function work(): string
    {
        return FineOcr::tmpDir();
    }

    private function dir(string $root, string $name, int $ageSeconds): string
    {
        $dir = $root.'/'.$name;
        mkdir($dir, 0700);
        file_put_contents($dir.'/page-1.png', 'synthetic');
        file_put_contents($dir.'/.hidden', 'synthetic');
        touch($dir, time() - $ageSeconds);

        return $dir;
    }

    public function test_the_command_removes_only_stale_ocr_and_vision_directories(): void
    {
        $staleOcr = $this->dir($this->work(), 'fine_ocrrun_stale', 2 * 3600);
        $staleVision = $this->dir($this->work(), 'fine_vision_stale', 2 * 3600);
        $fresh = $this->dir($this->work(), 'fine_vision_fresh', 60);
        $unrelated = $this->dir($this->work(), 'something_else', 5 * 3600);
        // The base itself (FINE_OCR_TMP_DIR, possibly a shared /tmp) is not ours to sweep.
        $besideWork = $this->dir($this->base, 'fine_vision_not_ours', 5 * 3600);

        $this->artisan('fine:sweep-ocr-temp')
            ->expectsOutputToContain('Removed 2 stale OCR temp')
            ->assertSuccessful();

        $this->assertDirectoryDoesNotExist($staleOcr);
        $this->assertDirectoryDoesNotExist($staleVision);
        $this->assertDirectoryExists($fresh, 'a run still in progress keeps its pages');
        $this->assertDirectoryExists($unrelated);
        $this->assertDirectoryExists($besideWork, 'the sweep scans exactly <base>/lf-ocr');
    }

    public function test_a_symlinked_entry_is_skipped_and_its_target_is_never_deleted(): void
    {
        $target = $this->dir($this->outside, 'fine_vision_target', 3 * 3600);
        symlink($target, $this->work().'/fine_vision_link');
        touch($target, time() - 3 * 3600);

        $this->assertSame(0, FineOcr::sweepStale());

        $this->assertFileExists($target.'/page-1.png', 'nothing outside the OCR work dir is deleted');
        $this->assertTrue(is_link($this->work().'/fine_vision_link'));
    }

    public function test_the_default_directory_is_on_the_storage_volume_and_created_owner_only(): void
    {
        $old = getenv('FINE_OCR_TMP_DIR');
        putenv('FINE_OCR_TMP_DIR=');
        try {
            $fine = (require base_path('config/services.php'))['fine'];
        } finally {
            $old === false ? putenv('FINE_OCR_TMP_DIR') : putenv('FINE_OCR_TMP_DIR='.$old);
        }
        $this->assertSame(storage_path('app/ocr-tmp'), $fine['ocr_tmp_dir']);
        config(['services.fine.ocr_tmp_dir' => '']);
        $this->assertSame(storage_path('app/ocr-tmp/lf-ocr'), FineOcr::tmpDir(), 'the default resolves under storage_path()');

        // A configured base that does not exist yet is created, with our 0700 lf-ocr in it.
        $nested = $this->base.'/created';
        config(['services.fine.ocr_tmp_dir' => $nested]);
        $this->assertSame($nested.'/lf-ocr', FineOcr::tmpDir());
        $this->assertSame('700', substr(sprintf('%o', fileperms($nested.'/lf-ocr')), -3));
    }

    public function test_the_cc_extraction_writes_where_the_sweep_looks(): void
    {
        // The PDF path of the CC OCR: pdfinfo/pdftoppm doubles record the
        // directory the service chose, then fail, so no provider call is made.
        $bin = $this->outside.'/bin';
        mkdir($bin, 0700);
        $record = $this->outside.'/chosen-dir';
        file_put_contents($bin.'/pdfinfo', "#!/bin/sh\necho \"\$(dirname \"\$1\")\" > ".escapeshellarg($record)."\necho 'Pages: 1'\n");
        file_put_contents($bin.'/pdftoppm', "#!/bin/sh\nexit 1\n");
        chmod($bin.'/pdfinfo', 0700);
        chmod($bin.'/pdftoppm', 0700);
        config([
            'services.fine.pdfinfo_bin' => $bin.'/pdfinfo',
            'services.fine.pdftoppm_bin' => $bin.'/pdftoppm',
            'services.citizen_card.enabled' => true,
            'services.citizen_card.legal_approved' => true,
            'services.citizen_card.provider_approved' => true,
            'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-not-a-secret',
            'services.mida.azure.deployment' => 'synthetic',
        ]);
        Http::preventStrayRequests();

        try {
            app(CitizenCardExtractionService::class)->extract("%PDF-1.4\n% synthetic only", 'application/pdf');
        } catch (\Throwable) {
            // Expected: the pdftoppm double fails.
        }

        $this->assertFileExists($record, 'the CC PDF path reached pdfinfo');
        $chosen = trim((string) file_get_contents($record));
        $this->assertSame(FineOcr::tmpDir(), dirname($chosen), 'CC OCR and the sweep resolve to the same directory');
        $this->assertMatchesRegularExpression('#/fine_vision_[0-9a-f]+$#', $chosen);
        $this->assertSame($this->base.'/lf-ocr', FineOcr::tmpDir());
        $this->assertSame([], glob($this->work().'/fine_vision_*') ?: [], 'and the run cleaned up after itself');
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
