<?php

namespace App\Console\Commands;

use App\Models\CancellationDebtBalance;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Bulk-import opening cancellation debt balances from the two Liliana workbooks:
 *  - Saldos dos Canselados 2026.xlsx  (cumulative cancellation debt per mediador)
 *  - Comissoes em atraso 2026.xlsx    (commissions owed, with 2025 rollover)
 *
 * Agents are matched by `users.agent_code`. For each matched user we replace any
 * existing `imported` ledger entries with a single new one equal to the sum of
 * their Saldos + Atraso values, then recalculate the running balance chain.
 *
 * This replaces the manual Tiago-only fix from Round 2 and makes the system's
 * saldo match Francisco's Excel books for every mediador.
 */
class ImportCancellationDebtExcel extends Command
{
    protected $signature = 'import:cancellation-debt-excel
                            {saldos : Path to Saldos dos Canselados workbook}
                            {atraso? : Path to Comissoes em atraso workbook (optional)}
                            {--dry-run : Show what would be imported without saving}
                            {--force : Skip confirmation prompt}';

    protected $description = "Import opening cancellation debt balances for all mediadores from Liliana's two Excel workbooks";

    public function handle(): int
    {
        $saldosPath = $this->argument('saldos');
        $atrasoPath = $this->argument('atraso');

        if (!file_exists($saldosPath)) {
            $this->error("Saldos file not found: {$saldosPath}");
            return Command::FAILURE;
        }
        if ($atrasoPath && !file_exists($atrasoPath)) {
            $this->error("Atraso file not found: {$atrasoPath}");
            return Command::FAILURE;
        }

        $this->info("Parsing Saldos workbook: {$saldosPath}");
        $saldosByCode = $this->parseSaldosWorkbook($saldosPath);
        $this->info("  Found " . count($saldosByCode) . " non-zero entries in Saldos.");

        $atrasoByCode = [];
        if ($atrasoPath) {
            $this->info("Parsing Atraso workbook: {$atrasoPath}");
            $atrasoByCode = $this->parseAtrasoWorkbook($atrasoPath);
            $this->info("  Found " . count($atrasoByCode) . " non-zero entries in Atraso.");
        }

        // Normalize codes to canonical form (strip leading zeros) so "022" and "22"
        // collapse into the same bucket when merging the two workbooks.
        $normalizeCode = fn($c) => ltrim((string) $c, '0') ?: '0';
        $normSaldos = [];
        foreach ($saldosByCode as $c => $v) {
            $k = $normalizeCode($c);
            $normSaldos[$k] = ($normSaldos[$k] ?? 0) + $v;
        }
        $normAtraso = [];
        foreach ($atrasoByCode as $c => $v) {
            $k = $normalizeCode($c);
            $normAtraso[$k] = ($normAtraso[$k] ?? 0) + $v;
        }

        // Merge: sum saldos + atraso per agent code
        $allCodes = array_unique(array_merge(array_keys($normSaldos), array_keys($normAtraso)));
        $merged = [];
        foreach ($allCodes as $code) {
            $saldo = $normSaldos[$code] ?? 0.0;
            $atraso = $normAtraso[$code] ?? 0.0;
            $total = round($saldo + $atraso, 2);
            if ($total > 0) {
                $merged[$code] = [
                    'total' => $total,
                    'saldos' => round($saldo, 2),
                    'atraso' => round($atraso, 2),
                ];
            }
        }

        $this->info("Merged " . count($merged) . " agents with positive opening balances.");

        // Clean orphan ledger entries (commission_id pointing to a deleted commission).
        // Without this, running the importer after a commission regeneration can leave
        // stale commission_deduction entries in the ledger and produce a wrong balance.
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
            if (!$this->confirm('Proceed with import? This will REPLACE existing imported entries for matched users.', true)) {
                $this->info('Import cancelled.');
                return Command::SUCCESS;
            }
        }

        $imported = 0;
        $skipped = 0;
        $notFound = [];

        $process = function () use ($merged, &$imported, &$skipped, &$notFound) {
            foreach ($merged as $code => $entry) {
                // Liliana's workbooks use 3-digit mediador codes ("003", "155", "275").
                // LF's `users.agent_code` column prefixes them with "1" ("1003", "1155").
                // Try multiple variants.
                $codeInt = (int) ltrim($code, '0');
                $candidates = [
                    $code,                                      // 003
                    (string) $codeInt,                          // 3
                    (string) (1000 + $codeInt),                 // 1003
                    str_pad((string) (1000 + $codeInt), 4, '0', STR_PAD_LEFT),
                ];
                $user = User::whereIn('agent_code', $candidates)->first();

                if (!$user) {
                    $notFound[] = "{$code} (tried " . implode(',', $candidates) . ") total {$entry['total']}€";
                    $skipped++;
                    continue;
                }

                $description = sprintf(
                    "Saldo inicial importado: %.2f€ (Saldos %.2f€ + Atraso %.2f€) — Liliana workbooks",
                    $entry['total'],
                    $entry['saldos'],
                    $entry['atraso']
                );

                $this->line("  {$code} → {$user->name} (id {$user->id}): {$entry['total']}€");

                if (!$this->option('dry-run')) {
                    // Delete any existing `imported` entries for this user so we don't
                    // double-count when the command is re-run.
                    $deleted = CancellationDebtBalance::where('user_id', $user->id)
                        ->where('entry_type', 'imported')
                        ->delete();
                    if ($deleted > 0) {
                        Log::info("ImportCancellationDebtExcel: removed {$deleted} stale imported entry(ies) for user {$user->id}");
                    }

                    // Recalculate balances for the remaining entries so the chain is
                    // consistent BEFORE we insert the new opening balance.
                    CancellationDebtBalance::recalculateBalancesFor($user->id);

                    // Insert the new opening balance. Use lockForUpdate to avoid races.
                    $latestEntry = CancellationDebtBalance::where('user_id', $user->id)
                        ->lockForUpdate()
                        ->orderByDesc('id')
                        ->first();
                    $currentBalance = $latestEntry ? (float) $latestEntry->balance_after : 0.0;
                    $newBalance = round($currentBalance + $entry['total'], 2);

                    CancellationDebtBalance::create([
                        'user_id' => $user->id,
                        'entry_type' => 'imported',
                        'amount' => $entry['total'],
                        'balance_after' => $newBalance,
                        'description' => $description,
                        'commission_id' => null,
                        'performed_by' => null,
                    ]);

                    // After insert, recalculate to keep the full chain consistent.
                    CancellationDebtBalance::recalculateBalancesFor($user->id);
                }

                $imported++;
            }
        };

        if ($this->option('dry-run')) {
            $process();
        } else {
            DB::transaction($process);
        }

        $this->info("Done. Imported: {$imported}, Skipped: {$skipped}");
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
        // calcFormulas=true (so SUBTOTAL rows return numbers), formatData=false (no currency formatting)
        $rows = $sheet->toArray(null, true, false, true);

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
        $rows = $sheet->toArray(null, true, false, true);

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
