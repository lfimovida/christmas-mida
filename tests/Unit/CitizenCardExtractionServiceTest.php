<?php

namespace Tests\Unit;

use App\Services\CitizenCard\CitizenCardExtractionService;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class CitizenCardExtractionServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.citizen_card.enabled' => true,
            'services.citizen_card.legal_approved' => true,
            'services.citizen_card.provider_approved' => true,
            'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-key',
            'services.mida.azure.deployment' => 'synthetic',
            'services.mida.azure.api_version' => '2024-10-21',
        ]);
    }

    private function png(): string
    {
        // Synthetic pixels only; no identity document or customer data.
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    private function response(array $fields, string $finish = 'stop'): array
    {
        return ['choices' => [['message' => ['content' => json_encode($fields)], 'finish_reason' => $finish]], 'usage' => []];
    }

    private function fields(): array
    {
        return [
            'name' => ['value' => 'Pessoa Sintética', 'confidence' => 0.95, 'status' => 'readable'],
            'birth_date' => ['value' => '1990-01-02', 'confidence' => 0.7, 'status' => 'readable'],
        ];
    }

    public function test_real_poppler_renders_a_synthetic_pdf_without_any_external_request(): void
    {
        $info = new \Symfony\Component\Process\Process(['pdfinfo', '-v']);
        try {
            $info->setTimeout(5)->run();
        } catch (\Throwable) {
            $this->markTestSkipped('Poppler is not installed in this test environment.');
        }
        if (! $info->isSuccessful()) {
            $this->markTestSkipped('Poppler is not installed in this test environment.');
        }
        $pdf = new \Dompdf\Dompdf;
        $pdf->loadHtml('<html><body><p>Fixture sintetica sem dados pessoais</p></body></html>');
        $pdf->render();
        Http::fake(['*' => Http::response($this->response($this->fields()), 200)]);
        $result = (new CitizenCardExtractionService)->extract($pdf->output(), 'application/pdf');
        $this->assertSame('Pessoa Sintética', $result['name']['value']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_starts_with($request['messages'][1]['content'][0]['image_url']['url'], 'data:image/png;base64,'));
    }

    public function test_only_validated_allowlisted_suggestions_are_returned_without_persistence(): void
    {
        Http::fake(['*' => Http::response($this->response($this->fields() + ['identifier' => 'discard-this']), 200)]);
        $result = (new CitizenCardExtractionService)->extract($this->png(), 'image/png');
        $this->assertSame(['name', 'birth_date'], array_keys($result));
        $this->assertSame('Pessoa Sintética', $result['name']['value']);
        $this->assertSame('low_confidence', $result['birth_date']['status']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => (float) $request['temperature'] === 0.0 && ! isset($request['tools']));
    }

    public function test_every_approval_gate_blocks_http_including_string_false(): void
    {
        Http::fake();
        foreach (['enabled', 'legal_approved', 'provider_approved'] as $gate) {
            config(['services.citizen_card.'.$gate => 'false']);
            $this->assertFalse(CitizenCardExtractionService::enabled());
            try {
                (new CitizenCardExtractionService)->extract($this->png(), 'image/png');
                $this->fail('Disabled extraction must fail closed.');
            } catch (RuntimeException $exception) {
                $this->assertNull($exception->getPrevious());
            }
            config(['services.citizen_card.'.$gate => true]);
        }
        Http::assertNothingSent();
    }

    public function test_invalid_formats_mime_mismatch_large_and_invalid_images_never_reach_provider(): void
    {
        Http::fake();
        foreach ([['not an image', 'image/png'], [$this->png(), 'image/jpeg'], [$this->png(), 'image/gif'], [str_repeat('x', 16 * 1024 * 1024 + 1), 'image/png']] as [$bytes, $mime]) {
            try {
                (new CitizenCardExtractionService)->extract($bytes, $mime);
                $this->fail('Invalid input must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertNull($exception->getPrevious());
            }
        }
        Http::assertNothingSent();
    }

    public function test_missing_ambiguous_and_inconsistent_values_are_not_invented(): void
    {
        $sequence = Http::fakeSequence();
        foreach (['missing', 'ambiguous', 'inconsistent'] as $status) {
            $fields = $this->fields();
            $fields['name']['status'] = $status;
            $fields['birth_date']['value'] = '2025-02-30';
            $sequence->push($this->response($fields), 200);
        }
        foreach (['missing', 'ambiguous', 'inconsistent'] as $status) {
            $result = (new CitizenCardExtractionService)->extract($this->png(), 'image/png');
            $this->assertSame(['value' => null, 'confidence' => null, 'status' => $status], $result['name']);
            $this->assertSame('inconsistent', $result['birth_date']['status']);
            $this->assertNull($result['birth_date']['value']);
        }
    }

    public function test_invalid_model_values_fail_closed(): void
    {
        $fields = $this->fields();
        $fields['name']['value'] = 'Identifier 123';
        $fields['birth_date']['confidence'] = 2;
        Http::fake(['*' => Http::response($this->response($fields), 200)]);
        $result = (new CitizenCardExtractionService)->extract($this->png(), 'image/png');
        $this->assertNull($result['name']['value']);
        $this->assertNull($result['birth_date']['value']);
    }

    public function test_image_metadata_is_removed_and_jpeg_is_supported(): void
    {
        Http::fake(['*' => Http::response($this->response($this->fields()), 200)]);
        $text = 'Comment'.chr(0).'SYNTHETIC-UNNECESSARY-METADATA';
        $chunk = pack('N', strlen($text)).'tEXt'.$text.pack('N', crc32('tEXt'.$text));
        $png = $this->png();
        $png = substr($png, 0, -12).$chunk.substr($png, -12).'SYNTHETIC-TRAILER';
        (new CitizenCardExtractionService)->extract($png, 'image/png');
        Http::assertSent(function ($request) {
            $url = $request['messages'][1]['content'][0]['image_url']['url'];
            $bytes = base64_decode(substr($url, strpos($url, ',') + 1));

            return ! str_contains($bytes, 'SYNTHETIC-UNNECESSARY-METADATA') && ! str_contains($bytes, 'SYNTHETIC-TRAILER');
        });
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        imagedestroy($image);
        $this->assertSame('Pessoa Sintética', (new CitizenCardExtractionService)->extract($jpeg, 'image/jpeg')['name']['value']);
        Http::assertSentCount(2);
    }

    public function test_oversized_dimensions_are_rejected_before_provider(): void
    {
        Http::fake();
        foreach ([[10001, 1], [5000, 5000]] as [$width, $height]) {
            $bytes = substr_replace($this->png(), pack('NN', $width, $height), 16, 8);
            try {
                (new CitizenCardExtractionService)->extract($bytes, 'image/png');
                $this->fail('Unsafe dimensions must be rejected.');
            } catch (RuntimeException $exception) {
                $this->assertNull($exception->getPrevious());
            }
        }
        Http::assertNothingSent();
    }

    public function test_provider_error_bodies_and_response_format_retry_are_redacted_from_logs(): void
    {
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logs) {
            $logs[] = [$event->message, $event->context];
        });
        Http::fakeSequence()->push(['error' => ['message' => 'response_format unsupported SYNTHETIC-PRIVATE-TEXT']], 400)
            ->push(['error' => ['message' => 'SYNTHETIC-PRIVATE-TEXT']], 500);
        try {
            (new CitizenCardExtractionService)->extract($this->png(), 'image/png');
            $this->fail('Provider failed.');
        } catch (RuntimeException $exception) {
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('SYNTHETIC-PRIVATE-TEXT', (string) $exception);
        }
        $this->assertStringNotContainsString('SYNTHETIC-PRIVATE-TEXT', json_encode($logs));
        Http::assertSentCount(2);
    }

    public function test_truncated_or_invalid_json_is_controlled(): void
    {
        $sequence = Http::fakeSequence();
        foreach ([['choices' => [['message' => ['content' => '{broken'], 'finish_reason' => 'stop']]], $this->response($this->fields(), 'length')] as $response) {
            $sequence->push($response, 200);
        }
        for ($index = 0; $index < 2; $index++) {
            try {
                (new CitizenCardExtractionService)->extract($this->png(), 'image/png');
                $this->fail('Malformed response must fail.');
            } catch (RuntimeException $exception) {
                $this->assertNull($exception->getPrevious());
            }
        }
    }

    private function pdfService(int $pages, bool $failRender = false): CitizenCardExtractionService
    {
        return new class($pages, $failRender, $this->png()) extends CitizenCardExtractionService
        {
            public function __construct(private int $pages, private bool $failRender, private string $pixel) {}

            protected function process(array $arguments): string
            {
                if (count($arguments) === 2) {
                    return 'Pages: '.$this->pages."\nEncrypted: no\n";
                }
                if ($this->failRender) {
                    throw new RuntimeException('Synthetic renderer failure');
                }
                file_put_contents(end($arguments).'.png', $this->pixel);

                return '';
            }
        };
    }

    public function test_scanned_pdf_is_bounded_and_temporary_files_are_removed_after_success_or_failure(): void
    {
        $dir = sys_get_temp_dir().'/cc-synthetic-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        config(['services.fine.ocr_tmp_dir' => $dir]);
        Http::fake(['*' => Http::response($this->response($this->fields()), 200)]);
        try {
            $result = $this->pdfService(2)->extract("%PDF-1.4\n% synthetic only", 'application/pdf');
            $this->assertSame('Pessoa Sintética', $result['name']['value']);
            Http::assertSent(fn ($request) => count($request['messages'][1]['content']) === 2);
            $this->assertSame([], glob($dir.'/lf-ocr/*'));
            foreach ([$this->pdfService(3), $this->pdfService(1, true)] as $service) {
                try {
                    $service->extract("%PDF-1.4\n% synthetic only", 'application/pdf');
                    $this->fail('Over-limit or failed PDF must be rejected.');
                } catch (RuntimeException $exception) {
                    $this->assertNull($exception->getPrevious());
                }
                $this->assertSame([], glob($dir.'/lf-ocr/*'));
            }
            Http::assertSentCount(1);
        } finally {
            @rmdir($dir.'/lf-ocr');
            rmdir($dir);
        }
    }

    /** #691: a shared or 0755 FINE_OCR_TMP_DIR keeps working, inside our own 0700 lf-ocr. */
    public function test_a_0755_configured_base_works_in_its_own_0700_subfolder(): void
    {
        $base = sys_get_temp_dir().'/cc-synthetic-open-'.bin2hex(random_bytes(8));
        mkdir($base, 0755);
        chmod($base, 0755);
        config(['services.fine.ocr_tmp_dir' => $base]);
        Http::fake(['*' => Http::response($this->response($this->fields()), 200)]);
        try {
            $result = $this->pdfService(1)->extract("%PDF-1.4\n% synthetic only", 'application/pdf');
            $this->assertSame('Pessoa Sintética', $result['name']['value']);
            $this->assertSame($base.'/lf-ocr', \App\Services\Fine\FineOcr::tmpDir());
            $this->assertSame('700', substr(sprintf('%o', fileperms($base.'/lf-ocr')), -3));
            $this->assertSame([], glob($base.'/lf-ocr/*'));
            $this->assertSame([$base.'/lf-ocr'], glob($base.'/*'), 'nothing is written beside it');
        } finally {
            @rmdir($base.'/lf-ocr');
            @rmdir($base);
        }
    }

    public function test_an_existing_lf_ocr_folder_of_ours_is_tightened_to_0700(): void
    {
        $base = sys_get_temp_dir().'/cc-synthetic-loose-'.bin2hex(random_bytes(8));
        mkdir($base.'/lf-ocr', 0700, true);
        chmod($base.'/lf-ocr', 0777);
        config(['services.fine.ocr_tmp_dir' => $base]);
        try {
            $this->assertSame($base.'/lf-ocr', \App\Services\Fine\FineOcr::tmpDir());
            clearstatcache();
            $this->assertSame('700', substr(sprintf('%o', fileperms($base.'/lf-ocr')), -3));
        } finally {
            @rmdir($base.'/lf-ocr');
            @rmdir($base);
        }
    }

    public function test_a_symlinked_lf_ocr_is_refused_and_nothing_reaches_its_target(): void
    {
        $base = sys_get_temp_dir().'/cc-synthetic-link-'.bin2hex(random_bytes(8));
        $target = $base.'-target';
        mkdir($base, 0700);
        mkdir($target, 0700);
        symlink($target, $base.'/lf-ocr');
        config(['services.fine.ocr_tmp_dir' => $base]);
        Http::fake(['*' => Http::response($this->response($this->fields()), 200)]);
        try {
            try {
                \App\Services\Fine\FineOcr::tmpDir();
                $this->fail('A symlinked lf-ocr must be refused.');
            } catch (RuntimeException) {
            }
            try {
                $this->pdfService(1)->extract("%PDF-1.4\n% synthetic only", 'application/pdf');
                $this->fail('The CC OCR must be unavailable.');
            } catch (RuntimeException $exception) {
                $this->assertNull($exception->getPrevious());
            }
            $this->assertSame([], glob($target.'/*'));
            Http::assertNothingSent();
        } finally {
            @unlink($base.'/lf-ocr');
            @rmdir($target);
            @rmdir($base);
        }
    }
}
