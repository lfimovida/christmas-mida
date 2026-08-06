<?php

namespace App\Imports;

use Maatwebsite\Excel\Concerns\ToCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class CancelledDataImport implements ToCollection
{
    protected $headers = [];

    public function collection(Collection $rows)
    {
        if ($rows->isEmpty()) {
            Log::warning("Excel file is empty or unreadable.");
            return;
        }

        Log::info("Apólices canceladas");

        // Read the first row as headers and map column indexes
        $this->mapHeaders($rows->first());

        // Process remaining rows
        foreach ($rows->skip(1) as $row) {
            $situacao = $this->getValue($row, 'Situacao');
            $modalidade = $this->getValue($row, 'Modalidade');
            $apolice = $this->getValue($row, 'Apolice');
            $dataVencimento = $this->getFormattedDate($row, 'Data Vencimento'); // Convert date properly
            $cobranca = $this->getValue($row, 'Cobrança');
            if ($situacao == '')
                continue;

            // If 'Situacao' is 'anulado', process the data
            if (strtolower(trim($situacao)) === 'anulado') {
                $formattedApolice = "$modalidade/$apolice";

                // Log extracted values
                Log::info("Apólice cancelada: $formattedApolice | Data de Vencimento: $dataVencimento");

                // Update existing policy with cancel_date
                $policy = \App\Models\Policy::where('number', $formattedApolice)->first();
                if ($policy) {
                    $wasCancelled = !is_null($policy->cancel_date);
                    // Never let an empty "Data Vencimento" cell UN-cancel a policy:
                    // a row with Situacao=anulado and no date used to write
                    // cancel_date = NULL, silently reverting cancellations set
                    // elsewhere (e.g. the RVS status sync) on every generation.
                    // Unknown date on a fresh cancellation → today.
                    $newCancelDate = $dataVencimento
                        ?: ($policy->cancel_date ? $policy->cancel_date : now()->toDateString());
                    $policy->update([
                        'cancel_date' => $newCancelDate
                    ]);
                    if (!$wasCancelled) {
                        \App\Models\PolicyStatusHistory::create([
                            'policy_id' => $policy->id,
                            'status' => 'cancelled',
                            'effective_date' => $dataVencimento,
                            'notes' => 'RVS import: Apólices em Anulação',
                        ]);
                    }
                    Log::info("Updated policy {$formattedApolice} with cancel_date: {$dataVencimento}");
                } else {
                    Log::warning("Policy not found: {$formattedApolice}");
                }
            }
        }
    }

    /**
     * Map column headers to their corresponding indexes.
     */
    private function mapHeaders($headerRow)
    {
        foreach ($headerRow as $index => $columnName) {
            $columnName = strtolower(trim($columnName));
            $this->headers[$columnName] = $index;
        }
    }

    /**
     * Get a column value safely by name.
     */
    private function getValue($row, $columnName)
    {
        $columnName = strtolower(trim($columnName));
        $index = $this->headers[$columnName] ?? null;
        return $index !== null ? ($row[$index] ?? null) : null;
    }

    /**
     * Convert Excel date format to a readable date.
     */
    private function getFormattedDate($row, $columnName)
    {
        $value = $this->getValue($row, $columnName);

        // Check if value is a number (Excel date format)
        if (is_numeric($value)) {
            return Date::excelToDateTimeObject($value)->format('Y-m-d'); // Format as YYYY-MM-DD
        }

        return $value; // Return as is if it's already a valid date string
    }
}
