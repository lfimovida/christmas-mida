<?php

namespace App\Services\Mida;

use Illuminate\Support\Facades\Process;
use RuntimeException;

class MidaDrePdfExtractor
{
    /** @return array{text: string, page_count: int} */
    public function extract(string $pdfPath, ?string $officialIdentifier = null): array
    {
        if (! is_file($pdfPath)) {
            throw new RuntimeException("Ficheiro DRE não encontrado: {$pdfPath}");
        }

        $binary = trim((string) config('services.mida.dre.pdftotext_bin', 'pdftotext')) ?: 'pdftotext';
        $command = [$binary];
        if ($officialIdentifier === null) {
            $command[] = '-layout';
        }
        array_push($command, '-enc', 'UTF-8', $pdfPath, '-');
        $result = Process::timeout(120)->run($command);
        if (! $result->successful()) {
            throw new RuntimeException('pdftotext falhou no PDF DRE: '.trim($result->errorOutput()));
        }

        $pages = preg_split('/\f/u', str_replace("\r\n", "\n", $result->output())) ?: [];
        $pages = array_values(array_filter($pages, fn (string $page) => trim($page) !== ''));

        $text = $this->normalizePages($pages);

        return [
            'text' => $officialIdentifier === null ? $text : $this->delimitDocument($text, $officialIdentifier),
            'page_count' => max(1, count($pages)),
        ];
    }

    public function delimitDocument(string $text, string $officialIdentifier): string
    {
        $lines = explode("\n", $text);
        $start = array_search($officialIdentifier, $lines, true);
        if ($start === false) {
            throw new RuntimeException("Identificador DRE não encontrado no PDF: {$officialIdentifier}");
        }

        $end = count($lines);
        for ($index = $start + 1; $index < $end; $index++) {
            if ($this->isOfficialIdentifier($lines[$index])) {
                $end = $index;

                break;
            }
        }

        return trim(implode("\n", array_slice($lines, $start, $end - $start)));
    }

    /** @param list<string> $pages */
    public function normalizePages(array $pages): string
    {
        $frequencies = [];
        $linesByPage = [];
        foreach ($pages as $page) {
            $seen = [];
            $lines = explode("\n", str_replace("\r", '', $page));
            foreach ($lines as $line) {
                $key = mb_strtolower($this->normalizeLine($line));
                if ($key !== '' && ! isset($seen[$key])) {
                    $seen[$key] = true;
                    $frequencies[$key] = ($frequencies[$key] ?? 0) + 1;
                }
            }
            $linesByPage[] = $lines;
        }

        $threshold = max(2, (int) ceil(max(1, count($pages)) * 0.5));
        $output = [];
        foreach ($linesByPage as $lines) {
            foreach ($lines as $line) {
                $normalized = $this->normalizeLine($line);
                $key = mb_strtolower($normalized);
                if ($normalized === '') {
                    $output[] = '';

                    continue;
                }
                if (($frequencies[$key] ?? 0) >= $threshold || $this->isBoilerplate($normalized)) {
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

    private function isBoilerplate(string $line): bool
    {
        return (bool) preg_match('/^(?:Diário da República,? \d+\.ª série|N\.º \d+|Pág\.? \d+|\d+)$/iu', $line)
            || (bool) preg_match('/^\d+\s+Diário da República/iu', $line)
            || (bool) preg_match('/^https?:\/\/dre\.pt/iu', $line);
    }

    private function isOfficialIdentifier(string $line): bool
    {
        return (bool) preg_match(
            '/^(?:Lei(?: Orgânica)?|Decreto(?:-Lei| Regulamentar)?|Portaria|Resolução(?: da Assembleia da República| do Conselho de Ministros)?|Aviso|Despacho|Declaração de Retificação|Norma Regulamentar)\s+n\.º\s+\d+(?:-[A-Z])?\/\d{4}(?:-[A-Z])?$/iu',
            $line
        );
    }
}
