<?php

namespace App\Services\Mida\External;

use Illuminate\Support\Facades\Process;
use RuntimeException;

class MidaExternalPdfExtractor
{
    /** @return array{text: string, page_count: int} */
    public function extract(string $pdfPath): array
    {
        if (! is_file($pdfPath)) {
            throw new RuntimeException("Documento oficial não encontrado: {$pdfPath}");
        }

        $binary = trim((string) config('services.mida.external.pdftotext_bin', 'pdftotext')) ?: 'pdftotext';
        $result = Process::timeout(180)->run([$binary, '-layout', '-enc', 'UTF-8', $pdfPath, '-']);
        if (! $result->successful()) {
            throw new RuntimeException('pdftotext falhou no documento oficial: '.trim($result->errorOutput()));
        }

        $pages = preg_split('/\f/u', str_replace("\r\n", "\n", $result->output())) ?: [];
        $pages = array_values(array_filter($pages, fn (string $page) => trim($page) !== ''));

        return ['text' => $this->normalizePages($pages), 'page_count' => max(1, count($pages))];
    }

    /** @param list<string> $pages */
    public function normalizePages(array $pages): string
    {
        $frequency = [];
        $pageLines = [];
        foreach ($pages as $page) {
            $seen = [];
            $lines = explode("\n", str_replace("\r", '', $page));
            foreach ($lines as $line) {
                $normalized = $this->normalizeLine($line);
                $key = mb_strtolower($normalized);
                if ($key !== '' && ! isset($seen[$key])) {
                    $seen[$key] = true;
                    $frequency[$key] = ($frequency[$key] ?? 0) + 1;
                }
            }
            $pageLines[] = $lines;
        }

        $threshold = max(2, (int) ceil(max(1, count($pages)) * 0.5));
        $output = [];
        foreach ($pageLines as $lines) {
            foreach ($lines as $line) {
                $normalized = $this->normalizeLine($line);
                $key = mb_strtolower($normalized);
                if ($normalized === '') {
                    $output[] = '';

                    continue;
                }
                if (($frequency[$key] ?? 0) >= $threshold || preg_match('/^(?:p[áa]g(?:ina)?\.?\s*)?\d+(?:\s*\/\s*\d+)?$/iu', $normalized)) {
                    continue;
                }
                $output[] = $normalized;
            }
            $output[] = '';
        }

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $output)));
    }

    private function normalizeLine(string $line): string
    {
        return trim((string) preg_replace('/[ \t]+/u', ' ', $line));
    }
}
