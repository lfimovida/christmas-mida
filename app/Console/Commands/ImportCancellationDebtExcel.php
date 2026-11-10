<?php

namespace App\Console\Commands;

use App\Models\CancellationDebtBalance;
use App\Models\User;
use App\Support\SpreadsheetSavedValues;
use App\Support\UnsavedFormulaException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Bulk-import opening balances from Liliana's two workbooks. The two docs cover
 * DIFFERENT concepts — do not conflate them:
 *
 *  - Comissoes em atraso 2026.xlsx    -> DÍVIDA de cancelados
 *      Per-agent commissions in arrears. Imported into
 *      `cancellation_debt_balances` with entry_type='imported'.
 *      DESATUALIZADO (LF-1651): este comando grava o valor como DÍVIDA
 *      (positivo, «o agente deve ao LF»), mas um valor positivo neste Excel é
 *      comissão que a empresa ainda deve ao consultor. A 11/06 as entradas
 *      importadas foram corrigidas para CRÉDITO (valor negativo, «a empresa
 *      deve ao consultor»); só a dívida real de cancelados (o 2.º bloco do
 *      Excel) ficou positiva. A página «Comissões a guardar» lê o crédito
 *      assim. Não voltar a correr sem rever o sinal.
 *
 *  - Saldos dos Canselados 2026.xlsx  -> FUNDO DE RETENÇÃO histórico
 *      Per-agent accumulated retention fund (5% withheld every month, capped at
 *      1000€). The Susana Franco row is exactly 1000,00€ which confirms this is
 *      where the cap lives. Imported into `users.opening_retention_fund`.
 *
 * Agents are matched by `users.agent_code`. For each matched user we replace
 * any existing imported values with fresh ones so the command is idempotent.
 */
class ImportCancellationDebtExcel extends Command
{
    protected $signature = 'import:cancellation-debt-excel
                            {atraso : Path to Comissoes em atraso workbook (source of DÍVIDA)}
                            {saldos? : Path to Saldos dos Canselados workbook (source of FUNDO DE RETENÇÃO)}
                            {--dry-run : Show what would be imported without saving}
                            {--force : Skip confirmation prompt}
                            {--sign-reviewed : LF-100722 — required to write. WARNING: still writes Atraso values as DEBT and deletes every imported row, including the consultants\' CREDITS (LF-1651). Fix the sign first}';

    protected $description = "Import opening dívida (from Comissoes em atraso) and opening retention fund (from Saldos dos Canselados) for all mediadores";

    public function handle(): int
    {
        // LF-100722 — grava como DÍVIDA o que no Excel é CRÉDITO do consultor e
        // substitui as entradas importadas (corrigidas a 11/06, LF-1651). O
        // --force não chega: só corre com --sign-reviewed, depois de rever o sinal.
        if (! $this->option('dry-run') && ! $this->option('sign-reviewed')) {
            $this->error('Recusado (LF-100722): este comando grava o crédito do consultor como dívida e substitui o que foi corrigido. Rever o sinal e correr com --sign-reviewed (ou --dry-run para ver).');

            return Command::FAILURE;
        }

        $atrasoPath = $this->argument('atraso');
        $saldosPath = $this->argument('saldos');

        if (!file_exists($atrasoPath)) {
            $this->error("Atraso (dívida) file not found: {$atrasoPath}");
            return Command::FAILURE;
        }
        if ($saldosPath && !file_exists($saldosPath)) {
            $this->error("Saldos (retention) file not found: {$saldosPath}");
            return Command::FAILURE;
        }

        // Both workbooks are read in full before anything is written. A formula
        // whose file carries no saved result (LF-1140: the engine is never run)
        // stops the import here, naming the sheet and the cell, rather than
        // turning a SUBTOTAL into a silent 0 in someone's opening balance.
        try {
            // --- DÍVIDA source: Comissões em atraso ---
            $this->info("Parsing Atraso workbook (dívida): {$atrasoPath}");
            $dividaByCode = $this->parseAtrasoWorkbook($atrasoPath);
            $this->info("  Found " . count($dividaByCode) . " non-zero dívida entries.");

            // --- RETENTION FUND source: Saldos dos Canselados ---
            $retentionByCode = [];
            if ($saldosPath) {
                $this->info("Parsing Saldos workbook (retention fund): {$saldosPath}");
                $retentionByCode = $this->parseSaldosWorkbook($saldosPath);
                $this->info("  Found " . count($retentionByCode) . " non-zero retention fund entries.");
            }
        } catch (UnsavedFormulaException $e) {
            $this->error($e->getMessage());
            Log::warning('ImportCancellationDebtExcel refused: ' . $e->getMessage());

            return Command::FAILURE;
        }

        // Normalize codes (strip leading zeros) so "022" and "22" collapse into the same bucket.
        $normalize = fn($c) => ltrim((string) $c, '0') ?: '0';
        $normDivida = [];
        foreach ($dividaByCode as $c => $v) {
            $k = $normalize($c);
            $normDivida[$k] = ($normDivida[$k] ?? 0) + $v;
        }
        $normRetention = [];
        foreach ($retentionByCode as $c => $v) {
            $k = $normalize($c);
            $normRetention[$k] = ($normRetention[$k] ?? 0) + $v;
        }

        $allCodes = array_unique(array_merge(array_keys($normDivida), array_keys($normRetention)));
        $this->info("Unique agent codes across both workbooks: " . count($allCodes));

        // Clean orphan ledger entries (commission_id pointing to a deleted commission).
        if (!$this->option('dry-run')) {
            $orphansDeleted = DB::delete(
                "DELETE cdb FROM cancellation_debt_balances cdb
                 LEFT JOIN commissions c ON cdb.commission_id = c.id
                 WHERE cdb.commission_id IS NOT NULL AND c.id IS NULL"
            );
            if ($orphansDeleted > 0) {
                $this->warn("Cleaned {$orphansDeleted} orphan ledger entry(ies) pointing to deleted commissions.");
                Log::info("ImportCancellationDebtExcel: cleaned {$orphansDeleted} orphan ledger entries");
            }
        }

        if ($this->option('dry-run')) {
            $this->warn('[DRY RUN] No data will be saved.');
        } elseif (!$this->option('force')) {
            if (!$this->confirm('Proceed with import? This will REPLACE existing imported values for matched users.', true)) {
                $this->info('Import cancelled.');
                return Command::SUCCESS;
            }
        }

        $dividaCount = 0;
        $retentionCount = 0;
        $skipped = 0;
        $notFound = [];

        $process = function () use ($allCodes, $normDivida, $normRetention, &$dividaCount, &$retentionCount, &$skipped, &$notFound) {
            foreach ($allCodes as $code) {
                $divida = round((float) ($normDivida[$code] ?? 0), 2);
                $retention = round((float) ($normRetention[$code] ?? 0), 2);

                if ($divida <= 0 && $retention <= 0) {
                    continue;
                }

                // Liliana's workbooks use the 3-digit mediador code ("003", "155"); LF's
                // users.agent_code prefixes with "1" ("1003", "1155"). Try multiple variants.
                $codeInt = (int) ltrim($code, '0');
                $candidates = [
                    $code,
                    (string) $codeInt,
                    (string) (1000 + $codeInt),
                    str_pad((string) (1000 + $codeInt), 4, '0', STR_PAD_LEFT),
                ];
                $user = User::whereIn('agent_code', $candidates)->first();

                if (!$user) {
                    $notFound[] = "{$code} (tried " . implode(',', $candidates) . ") divida {$divida}€ retention {$retention}€";
                    $skipped++;
                    continue;
                }

                $this->line(sprintf(
                    "  %s → %s (id %d): dívida %.2f€ | retenção %.2f€",
                    $code,
                    $user->name,
                    $user->id,
                    $divida,
                    $retention
                ));

                if ($this->option('dry-run')) {
                    if ($divida > 0) $dividaCount++;
                    if ($retention > 0) $retentionCount++;
                    continue;
                }

                // --- DÍVIDA: write to cancellation_debt_balances ---
                if ($divida > 0) {
                    // Delete existing imported entries so we're idempotent.
                    $deleted = CancellationDebtBalance::where('user_id', $user->id)
                        ->where('entry_type', 'imported')
                        ->delete();
                    if ($deleted > 0) {
                        Log::info("ImportCancellationDebtExcel: removed {$deleted} stale imported entry(ies) for user {$user->id}");
                    }
                    CancellationDebtBalance::recalculateBalancesFor($user->id);

                    $latestEntry = CancellationDebtBalance::where('user_id', $user->id)
                        ->lockForUpdate()
                        ->orderByDesc('id')
                        ->first();
                    $currentBalance = $latestEntry ? (float) $latestEntry->balance_after : 0.0;
                    $newBalance = round($currentBalance + $divida, 2);

                    CancellationDebtBalance::create([
                        'user_id' => $user->id,
                        'entry_type' => 'imported',
                        'amount' => $divida,
                        'balance_after' => $newBalance,
                        'description' => "Saldo inicial importado: {$divida}€ — Comissões em atraso 2026",
                        'commission_id' => null,
                        'performed_by' => null,
                    ]);

                    CancellationDebtBalance::recalculateBalancesFor($user->id);
                    $dividaCount++;
                } else {
                    // If this user has retention but no dívida, don't leave a stale imported debt entry.
                    $deleted = CancellationDebtBalance::where('user_id', $user->id)
                        ->where('entry_type', 'imported')
                        ->delete();
                    if ($deleted > 0) {
                        CancellationDebtBalance::recalculateBalancesFor($user->id);
                    }
                }

                // --- RETENTION FUND: write to users.opening_retention_fund ---
                if ($retention > 0) {
                    $user->opening_retention_fund = $retention;
                    $user->save();
                    $retentionCount++;
                } else {
                    if ((float) ($user->opening_retention_fund ?? 0) !== 0.0) {
                        $user->opening_retention_fund = 0;
                        $user->save();
                    }
                }
            }
        };

        if ($this->option('dry-run')) {
            $process();
        } else {
            DB::transaction($process);
        }

        $this->info("Done. Dívida entries: {$dividaCount}, Retention entries: {$retentionCount}, Skipped: {$skipped}");
        if (!empty($notFound)) {
            $this->warn("Agents not found in users table (" . count($notFound) . "):");
            foreach ($notFound as $line) {
                $this->line("  - {$line}");
            }
        }

        return Command::SUCCESS;
    }

    /**
     * Parse the "Saldos dos Canselados 2026" workbook and return an associative
     * array keyed by agent_code with the value from the "Totais:" row.
     *
     * Layout:
     *   Row 2: header with mediador names + agent codes appended
     *          ("Tiago Teixeira 003", "Paulo Reis  155", ...). Last column is "Totais:".
     *   Last row: "Totais:" row with the accumulated value per mediador.
     */
    private function parseSaldosWorkbook(string $path): array
    {
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();
        // LF-1140: a Total/SUBTOTAL saved as 0 over non-zero inputs is the
        // placeholder of a book written without recalculation — refuse it
        // (the caller stores nothing) instead of wiping a balance to 0.
        SpreadsheetSavedValues::assertNoZeroPlaceholders($sheet);
        // SUBTOTAL rows read as the number the workbook saved (LF-1140: the
        // formula is never run here); no currency formatting.
        $rows = SpreadsheetSavedValues::toArray($sheet, cellRef: true, strict: true);

        // Find the header row by locating "Mediadores:" in column A
        $headerRow = [];
        foreach ($rows as $r) {
            if (strcasecmp(trim((string) ($r['A'] ?? '')), 'Mediadores:') === 0) {
                $headerRow = $r;
                break;
            }
        }

        // Find the last "Totais:" row (there may be multiple sections)
        $totalsRow = null;
        foreach ($rows as $r) {
            $firstCell = trim((string) ($r['A'] ?? ''));
            if (strcasecmp($firstCell, 'Totais:') === 0) {
                $totalsRow = $r;
            }
        }

        if (!$totalsRow) {
            $this->warn("  No 'Totais:' row found in Saldos workbook.");
            return [];
        }

        $result = [];
        foreach ($headerRow as $col => $label) {
            $label = trim((string) $label);
            if ($label === '' || strcasecmp($label, 'Mediadores:') === 0 || strcasecmp($label, 'Totais:') === 0) {
                continue;
            }

            // Extract agent code from label: "Tiago Teixeira 003" → "003"
            if (!preg_match('/(\d{2,4})\s*$/', $label, $m)) {
                continue;
            }
            $code = $m[1];

            $raw = $totalsRow[$col] ?? 0;
            $value = (float) (is_numeric($raw) ? $raw : str_replace(',', '.', (string) $raw));
            if ($value > 0) {
                $result[$code] = ($result[$code] ?? 0) + $value;
            }
        }

        return $result;
    }

    /**
     * Parse the "Comissoes em atraso 2026" workbook and return an associative
     * array keyed by agent_code. Sums the "Total" column (2026 YTD) + "2025"
     * rollover column per row.
     *
     * Layout:
     *   Header: "" | Dezembro | Janeiro | Fevereiro | ... | Novembro | Total | 2025 | Retencao
     *   Rows: "Edson Lazaro-105" | monthly values... | total | 2025 | ...
     *   There may be multiple sections in the same sheet; we iterate all rows.
     */
    private function parseAtrasoWorkbook(string $path): array
    {
        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();
        // LF-1140: a Total/SUBTOTAL saved as 0 over non-zero inputs is the
        // placeholder of a book written without recalculation — refuse it
        // (the caller stores nothing) instead of wiping a balance to 0.
        SpreadsheetSavedValues::assertNoZeroPlaceholders($sheet);
        $rows = SpreadsheetSavedValues::toArray($sheet, cellRef: true, strict: true);

        // Find header row(s) by looking for "Dezembro" in column B
        // and record the column indices of Total and 2025 relative to that header.
        $result = [];
        $headerByColumn = null;
        $totalCol = null;
        $year2025Col = null;
        $agentNameCol = null;

        foreach ($rows as $rowIndex => $r) {
            // Detect a new header row — any cell in the row containing "Dezembro"
            $hasDezembro = false;
            foreach ($r as $col => $label) {
                if (strcasecmp(trim((string) $label), 'Dezembro') === 0) {
                    $hasDezembro = true;
                    break;
                }
            }

            if ($hasDezembro) {
                $headerByColumn = $r;
                $totalCol = null;
                $year2025Col = null;
                foreach ($r as $col => $label) {
                    $label = trim((string) $label);
                    if (strcasecmp($label, 'Total') === 0) {
                        $totalCol = $col;
                    } elseif (strcasecmp($label, '2025') === 0) {
                        $year2025Col = $col;
                    }
                }
                // The agent-name column is the column immediately before "Dezembro"
                foreach ($r as $col => $label) {
                    if (strcasecmp(trim((string) $label), 'Dezembro') === 0) {
                        $agentNameCol = chr(ord($col) - 1);
                        break;
                    }
                }
                continue;
            }

            if (!$headerByColumn || !$totalCol || !$agentNameCol) {
                continue;
            }

            $nameCell = trim((string) ($r[$agentNameCol] ?? ''));
            if ($nameCell === '' || strcasecmp($nameCell, 'TOTAL') === 0) {
                continue;
            }

            // Extract agent code from label: "Edson Lazaro-105" → "105", "Ana Vieira-22" → "22"
            if (!preg_match('/-\s*(\d{1,4})\s*$/', $nameCell, $m)) {
                continue;
            }
            $code = $m[1];

            $total = 0.0;
            if (isset($r[$totalCol]) && is_numeric($r[$totalCol])) {
                $total += (float) $r[$totalCol];
            }
            if ($year2025Col && isset($r[$year2025Col]) && is_numeric($r[$year2025Col])) {
                $total += (float) $r[$year2025Col];
            }

            if ($total != 0) {
                $result[$code] = ($result[$code] ?? 0) + $total;
            }
        }

        // Filter out non-positive totals (negatives here mean the agent is OWED money, not that they owe)
        return array_filter($result, fn($v) => $v > 0);
    }
}
