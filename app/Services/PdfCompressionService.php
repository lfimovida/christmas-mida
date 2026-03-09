<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class PdfCompressionService
{
    protected string $gsBinary;
    protected string $gsPreset;
    protected bool $enabled;

    public function __construct()
    {
        $this->enabled = config('services.pdf_compression.enabled', true);
        $this->gsBinary = config('services.pdf_compression.gs_binary', '/bin/gs');
        $this->gsPreset = config('services.pdf_compression.gs_preset', '/ebook');
    }

    /**
     * Check if Ghostscript is available and PDF compression is enabled.
     */
    public function isAvailable(): bool
    {
        if (!$this->enabled) {
            return false;
        }

        if (!function_exists('proc_open')) {
            return false;
        }

        return file_exists($this->gsBinary) && is_executable($this->gsBinary);
    }

    /**
     * Compress a PDF file on disk.
     *
     * @param  string  $inputPath  Absolute path to the PDF file
     * @return array{compressed: bool, path: string, originalSize: int, compressedSize: int}
     */
    public function compress(string $inputPath): array
    {
        $originalSize = filesize($inputPath);

        if (!$this->isAvailable()) {
            return [
                'compressed' => false,
                'path' => $inputPath,
                'originalSize' => $originalSize,
                'compressedSize' => $originalSize,
            ];
        }

        $outputPath = tempnam(sys_get_temp_dir(), 'lf_pdf_');

        try {
            $process = new Process([
                $this->gsBinary,
                '-sDEVICE=pdfwrite',
                '-dCompatibilityLevel=1.4',
                '-dPDFSETTINGS=' . $this->gsPreset,
                '-dNOPAUSE',
                '-dBATCH',
                '-dQUIET',
                '-sOutputFile=' . $outputPath,
                $inputPath,
            ]);

            $process->setTimeout(300);
            $process->run();

            if (!$process->isSuccessful() || !file_exists($outputPath)) {
                Log::warning('PDF compression failed via Ghostscript', [
                    'input' => basename($inputPath),
                    'exitCode' => $process->getExitCode(),
                    'error' => $process->getErrorOutput(),
                ]);
                return [
                    'compressed' => false,
                    'path' => $inputPath,
                    'originalSize' => $originalSize,
                    'compressedSize' => $originalSize,
                ];
            }

            $compressedSize = filesize($outputPath);

            // If output is larger or same, discard it
            if ($compressedSize >= $originalSize) {
                Log::info('PDF compression skipped — output not smaller', [
                    'file' => basename($inputPath),
                    'originalSize' => $originalSize,
                    'compressedSize' => $compressedSize,
                ]);
                return [
                    'compressed' => false,
                    'path' => $inputPath,
                    'originalSize' => $originalSize,
                    'compressedSize' => $originalSize,
                ];
            }

            // Replace input with compressed version
            copy($outputPath, $inputPath);

            Log::info('PDF compressed successfully', [
                'file' => basename($inputPath),
                'originalSize' => $originalSize,
                'compressedSize' => $compressedSize,
                'reduction' => round((1 - $compressedSize / $originalSize) * 100, 1) . '%',
            ]);

            return [
                'compressed' => true,
                'path' => $inputPath,
                'originalSize' => $originalSize,
                'compressedSize' => $compressedSize,
            ];
        } finally {
            if (file_exists($outputPath) && $outputPath !== $inputPath) {
                @unlink($outputPath);
            }
        }
    }

    /**
     * Compress PDF content from memory (for ZIP extraction flow).
     *
     * @param  string  $pdfContent  Raw PDF content
     * @return array{compressed: bool, content: string, originalSize: int, compressedSize: int}
     */
    public function compressContent(string $pdfContent): array
    {
        $originalSize = strlen($pdfContent);

        if (!$this->isAvailable()) {
            return [
                'compressed' => false,
                'content' => $pdfContent,
                'originalSize' => $originalSize,
                'compressedSize' => $originalSize,
            ];
        }

        $inputPath = tempnam(sys_get_temp_dir(), 'lf_pdfi_');
        $outputPath = tempnam(sys_get_temp_dir(), 'lf_pdfo_');

        try {
            file_put_contents($inputPath, $pdfContent);

            $process = new Process([
                $this->gsBinary,
                '-sDEVICE=pdfwrite',
                '-dCompatibilityLevel=1.4',
                '-dPDFSETTINGS=' . $this->gsPreset,
                '-dNOPAUSE',
                '-dBATCH',
                '-dQUIET',
                '-sOutputFile=' . $outputPath,
                $inputPath,
            ]);

            $process->setTimeout(300);
            $process->run();

            if (!$process->isSuccessful() || !file_exists($outputPath)) {
                Log::warning('PDF content compression failed via Ghostscript', [
                    'exitCode' => $process->getExitCode(),
                    'error' => $process->getErrorOutput(),
                ]);
                return [
                    'compressed' => false,
                    'content' => $pdfContent,
                    'originalSize' => $originalSize,
                    'compressedSize' => $originalSize,
                ];
            }

            $compressedContent = file_get_contents($outputPath);
            $compressedSize = strlen($compressedContent);

            if ($compressedSize >= $originalSize) {
                Log::info('PDF content compression skipped — output not smaller', [
                    'originalSize' => $originalSize,
                    'compressedSize' => $compressedSize,
                ]);
                return [
                    'compressed' => false,
                    'content' => $pdfContent,
                    'originalSize' => $originalSize,
                    'compressedSize' => $originalSize,
                ];
            }

            Log::info('PDF content compressed successfully', [
                'originalSize' => $originalSize,
                'compressedSize' => $compressedSize,
                'reduction' => round((1 - $compressedSize / $originalSize) * 100, 1) . '%',
            ]);

            return [
                'compressed' => true,
                'content' => $compressedContent,
                'originalSize' => $originalSize,
                'compressedSize' => $compressedSize,
            ];
        } finally {
            @unlink($inputPath);
            if (file_exists($outputPath)) {
                @unlink($outputPath);
            }
        }
    }
}
