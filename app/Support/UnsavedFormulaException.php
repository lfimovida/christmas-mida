<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Cell;

/**
 * A spreadsheet cell holds a formula but the file carries no result for it
 * (LF-1140). The formula engine is never run, so the value is unknown: the
 * money imports refuse the file instead of storing a silent 0.
 */
class UnsavedFormulaException extends \RuntimeException
{
    public function __construct(
        public readonly string $sheetName,
        public readonly string $coordinate,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function at(Cell $cell): self
    {
        $sheet = $cell->getWorksheet()->getTitle();

        return self::forCell($sheet, $cell->getCoordinate(), 'a fórmula não tem valor gravado');
    }

    public static function forCell(string $sheet, string $coordinate, string $why): self
    {
        return new self($sheet, $coordinate, sprintf(
            "Folha «%s», célula %s: %s. Abra o ficheiro no Excel, grave-o (para guardar os resultados das fórmulas) e volte a importar. Nada foi gravado.",
            $sheet,
            $coordinate,
            $why,
        ));
    }
}
