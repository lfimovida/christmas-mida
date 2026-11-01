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
 * A formula cell reads as the result the file saved with it (its cached
 * value, which is what Excel shows). A formula with NO saved result (no <v>
 * in the xlsx, every CSV "=..." cell) is not a number we know:
 *  - lenient readers (the RVS snapshot and detector) get null, never 0, so
 *    the cell is "unreadable", exactly like an empty one;
 *  - strict readers (the money imports) get an UnsavedFormulaException that
 *    names the sheet and the cell, so they can refuse the whole file instead
 *    of storing a silent 0.
 *
 * Cells without formulas read exactly as before.
 *
 * Limit: a file written by a tool without pre-calculation may carry <v>0</v>
 * as a placeholder; once loaded it is indistinguishable from a real saved 0.
 * Callers for whom a 0 is implausible must check it themselves (the carteira
 * import refuses a 0 annualised amount next to a positive charge).
 */
final class SpreadsheetSavedValues
{
    /**
     * Same shape as `$sheet->toArray(null, …, false, $cellRef)`: 0-based
     * rows and columns, or (with $cellRef) row numbers and column letters.
     *
     * @return array<int|string,array<int|string,mixed>>
     *
     * @throws UnsavedFormulaException when $strict and a formula has no saved result
     */
    public static function toArray(Worksheet $sheet, bool $cellRef = false, bool $strict = false): array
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
                $rows[$rowKey][$colKey] = self::value($cell, $strict);
            }
        }

        return $rows;
    }

    /**
     * One cell: its plain value, or for a formula the result the file saved.
     * A formula with no saved result is null (lenient) or an exception (strict).
     *
     * @throws UnsavedFormulaException
     */
    public static function value(Cell $cell, bool $strict = false): mixed
    {
        if (! $cell->isFormula()) {
            return $cell->getValue();
        }

        if (! self::hasSavedResult($cell)) {
            if ($strict) {
                throw UnsavedFormulaException::at($cell);
            }

            return null;
        }

        return $cell->getOldCalculatedValue();
    }

    /** False only for a formula whose file carries no result for it. */
    public static function hasSavedResult(Cell $cell): bool
    {
        if (! $cell->isFormula()) {
            return true;
        }

        $cached = $cell->getOldCalculatedValue();

        // Some readers leave the formula text where no result was saved.
        return $cached !== null && ! (is_string($cached) && str_starts_with($cached, '='));
    }

    /** A range larger than this is not expanded (a whole-column SUM, say). */
    private const MAX_INPUT_CELLS = 20000;

    /**
     * Refuse the <v>0</v> placeholder a book written without pre-calculation
     * carries: a formula whose saved result is 0 while one of the same-sheet
     * cells it reads is a non-zero number. Excel itself never saves that for
     * the sums and totals these imports read, so it means "not calculated",
     * not "zero".
     *
     * Only plain same-sheet references (B2, B2:B9, $B$2) are followed; a
     * formula that legitimately nets to 0 over non-zero inputs (=B2-B2) would
     * be refused too, which for an opening balance is the safe side.
     *
     * @throws UnsavedFormulaException naming the formula cell
     */
    public static function assertNoZeroPlaceholders(Worksheet $sheet): void
    {
        foreach ($sheet->getCoordinates() as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            if (! $cell->isFormula() || ! self::hasSavedResult($cell)) {
                continue;
            }
            $saved = $cell->getOldCalculatedValue();
            if (! is_numeric($saved) || (float) $saved != 0.0) {
                continue;
            }

            foreach (self::inputCells((string) $cell->getValue()) as $input) {
                if ($input === $coordinate || ! $sheet->cellExists($input)) {
                    continue;
                }
                $value = self::value($sheet->getCell($input), strict: true);
                if (is_numeric($value) && (float) $value != 0.0) {
                    throw UnsavedFormulaException::forCell(
                        $sheet->getTitle(),
                        $coordinate,
                        "a fórmula tem 0 gravado mas lê {$input} = {$value} — o ficheiro foi gravado sem recalcular as fórmulas",
                    );
                }
            }
        }
    }

    /**
     * Same-sheet cells a formula references, ranges expanded.
     *
     * @return string[]
     */
    private static function inputCells(string $formula): array
    {
        // Drop string literals so "A1" inside quotes is not read as a reference.
        $formula = preg_replace('/"(?:[^"]|"")*"/', '""', $formula);

        preg_match_all(
            '/(?<![A-Za-z0-9_.!$:])\$?([A-Z]{1,3})\$?(\d+)(?::\$?([A-Z]{1,3})\$?(\d+))?(?![A-Za-z0-9_(!])/',
            $formula,
            $matches,
            PREG_SET_ORDER,
        );

        $cells = [];
        foreach ($matches as $m) {
            $from = $m[1] . $m[2];
            if (empty($m[3])) {
                $cells[] = $from;
                continue;
            }
            $to = $m[3] . $m[4];
            $rows = abs((int) $m[4] - (int) $m[2]) + 1;
            $cols = abs(Coordinate::columnIndexFromString($m[3]) - Coordinate::columnIndexFromString($m[1])) + 1;
            if ($rows * $cols > self::MAX_INPUT_CELLS) {
                continue;
            }
            array_push($cells, ...Coordinate::extractAllCellReferencesInRange("{$from}:{$to}"));
        }

        return array_values(array_unique($cells));
    }

    /**
     * Every formula cell of the sheet must carry a saved result.
     *
     * @throws UnsavedFormulaException naming the first one that does not
     */
    public static function assertAllSaved(Worksheet $sheet): void
    {
        foreach ($sheet->getCoordinates() as $coordinate) {
            $cell = $sheet->getCell($coordinate);
            if (! self::hasSavedResult($cell)) {
                throw UnsavedFormulaException::at($cell);
            }
        }
    }
}
