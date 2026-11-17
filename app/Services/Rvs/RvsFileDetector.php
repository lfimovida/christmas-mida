<?php

namespace App\Services\Rvs;

use App\Support\SpreadsheetSavedValues;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Identifies which Real Vida report an uploaded file is, by looking INSIDE it.
 *
 * RVS exports every report under the same file name ("ListaDeRecibos.xls"), so
 * the browser's "(25)", "(26)" suffix is just download order — it carries no
 * meaning and shifts every month. Classifying by file name (the previous
 * approach) therefore never matched anything. The content, on the other hand,
 * is unambiguous:
 *
 *   Situacao    Coluna exclusiva     Relatório
 *   ---------------------------------------------------------------
 *   em cobrança  Dias Em Atraso      Apólices com atraso de pagamento
 *   em cobrança  Data Anulação       Apólices em processo de anulação
 *   em cobrança  —                   Apólices com recibos em cobrança
 *   cobrado      —                   Recibos cobrados
 *   anulado      —                   Recibos anulados
 */
class RvsFileDetector
{
    /** How many rows to read before giving up on finding a Situacao value. */
    private const PROBE_ROWS = 8;

    /** Report names as Real Vida writes them on its own dashboard. */
    public const LABELS = [
        'in-collection'        => 'Apólices com recibos em cobrança',
        'overdue'              => 'Apólices com atraso de pagamento',
        'cancellation-process' => 'Apólices em processo de anulação',
        'paid-receipts'        => 'Recibos cobrados',
        'cancelled-receipts'   => 'Recibos anulados',
    ];

    /**
     * @return array{key: string, label: string}|null  null when unrecognised.
     */
    public function detect(string $path): ?array
    {
        [$header, $rows] = $this->probe($path);

        if (empty($header)) {
            return null;
        }

        $situacao = $this->firstSituacao($header, $rows);
        if ($situacao === null) {
            return null;
        }

        // Situacao decides first. The exclusive-column rule is only a tiebreak
        // BETWEEN the three reports that all say "em cobrança" — applying it
        // before looking at Situacao would misfile any other report that ever
        // gained a "Dias Em Atraso" or "Data Anulação" column, and since a sync
        // replaces the stored rows of whatever report it thinks it has, that
        // would wipe one card and leave another permanently empty.
        if (str_contains($situacao, 'cobranca')) {
            return match (true) {
                in_array('dias em atraso', $header, true) => $this->result('overdue'),
                in_array('data anulacao', $header, true)  => $this->result('cancellation-process'),
                default => $this->result('in-collection'),
            };
        }

        return match (true) {
            str_contains($situacao, 'cobrado') => $this->result('paid-receipts'),
            str_contains($situacao, 'anulado') => $this->result('cancelled-receipts'),
            default => null,
        };
    }

    /** @return array{key: string, label: string} */
    private function result(string $key): array
    {
        return ['key' => $key, 'label' => self::LABELS[$key] ?? $key];
    }

    /**
     * Read the header row plus a few data rows, normalised for comparison.
     *
     * @return array{0: string[], 1: array<int,array>}
     */
    private function probe(string $path): array
    {
        // PhpSpreadsheet's binary XLS reader emits E_WARNING on RVS quirks.
        set_error_handler(fn ($errno) => in_array($errno, [E_WARNING, E_NOTICE, E_DEPRECATED], true));

        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setReadDataOnly(true);
            if (method_exists($reader, 'setReadFilter')) {
                $reader->setReadFilter(new class implements IReadFilter {
                    public function readCell($column, $row, $worksheetName = ''): bool
                    {
                        return $row <= RvsFileDetector::probeRowLimit();
                    }
                });
            }
            $sheet = $reader->load($path)->getActiveSheet();
            // LF-1140 hardening: calculateFormulas=false — a formula cell in
            // the probed rows reads as the value the file saved, never run.
            $rows  = SpreadsheetSavedValues::toArray($sheet);
        } catch (\Throwable) {
            return [[], []];
        } finally {
            restore_error_handler();
        }

        $header = array_map(fn ($c) => $this->normalise((string) $c), $rows[0] ?? []);

        return [$header, array_slice($rows, 1)];
    }

    /** Exposed so the anonymous read filter can reach the row budget. */
    public static function probeRowLimit(): int
    {
        return self::PROBE_ROWS + 1;
    }

    /** @param string[] $header */
    private function firstSituacao(array $header, array $rows): ?string
    {
        $col = array_search('situacao', $header, true);
        if ($col === false) {
            return null;
        }

        foreach ($rows as $row) {
            $value = $this->normalise((string) ($row[$col] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /** Lowercase, accent-free, trimmed — RVS is inconsistent with both. */
    private function normalise(string $value): string
    {
        return trim(Str::lower(Str::ascii($value)));
    }
}
