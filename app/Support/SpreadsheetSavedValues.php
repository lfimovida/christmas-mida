<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Read a spreadsheet the way the file stored it: formulas are NEVER evaluated
 * (LF-1140 hardening).
 *
 * PhpSpreadsheet's calculation engine runs on any formula cell when asked for
 * a calculated value (`toArray(calculateFormulas: true)`,
 * `getCalculatedValue()`), and the CSV reader turns a text cell starting with
 * "=" into a formula. The engine implements functions such as WEBSERVICE(). On
 * this install WEBSERVICE cannot fetch, because no HTTP client is configured,
 * but an uploaded file should not reach the engine at all.
 *
 * A formula cell reads as the result Excel saved with it (the cached value),
 * which is the same number Excel shows. A formula with no saved result (every
 * CSV one, or a file written without pre-calculation) reads as null. Cells
 * without formulas read exactly as before.
 */
final class SpreadsheetSavedValues
{
    /**
     * Same shape as `$sheet->toArray(null, …, false, $cellRef)`: 0-based
     * rows and columns, or (with $cellRef) row numbers and column letters.
     *
     * @return array<int|string,array<int|string,mixed>>
     */
    public static function toArray(Worksheet $sheet, bool $cellRef = false): array
    {
        $rows = $sheet->toArray(null, false, false, $cellRef);

        foreach ($sheet->getCoordinates(false) as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            if (! $cell->isFormula()) {
                continue;
            }
            [$column, $row] = Coordinate::coordinateFromString($coordinate);
            $rowKey = $cellRef ? (int) $row : (int) $row - 1;
            $colKey = $cellRef ? $column : Coordinate::columnIndexFromString($column) - 1;
            if (array_key_exists($rowKey, $rows)) {
                $rows[$rowKey][$colKey] = self::saved($cell);
            }
        }

        return $rows;
    }

    /** One cell: its plain value, or for a formula the result the file saved. */
    public static function value(Cell $cell): mixed
    {
        return $cell->isFormula() ? self::saved($cell) : $cell->getValue();
    }

    private static function saved(Cell $cell): mixed
    {
        $cached = $cell->getOldCalculatedValue();

        // Some readers leave the formula text where no result was saved.
        return (is_string($cached) && str_starts_with($cached, '=')) ? null : $cached;
    }
}
