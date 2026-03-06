<?php

namespace App\Console\Commands;

use App\Models\CancellationDebtBalance;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportCancellationDebt extends Command
{
    protected $signature = 'import:cancellation-debt
                            {path : Path to the CSV file}
                            {--dry-run : Show what would be imported without saving}
                            {--force : Skip confirmation prompt}';

    protected $description = 'Import historical cancellation debt balances from a CSV file';

    public function handle(): int
    {
        $path = $this->argument('path');

        if (!file_exists($path)) {
            $this->error("File not found: {$path}");
            return Command::FAILURE;
        }

        $rows = array_map('str_getcsv', file($path));
        $headers = array_shift($rows);
        // Strip UTF-8 BOM from first header column (Excel exports)
        if (!empty($headers)) {
            $headers[0] = ltrim($headers[0], "\xEF\xBB\xBF");
        }

        if (empty($rows)) {
            $this->warn('No data rows found in the CSV.');
            return Command::SUCCESS;
        }

        $this->info("Found " . count($rows) . " rows to import.");

        if ($this->option('dry-run')) {
            $this->warn('[DRY RUN] No data will be saved.');
        } elseif (!$this->option('force')) {
            if (!$this->confirm('Proceed with import?', true)) {
                $this->info('Import cancelled.');
                return Command::SUCCESS;
            }
        }

        $imported = 0;
        $skipped = 0;
        $duplicates = 0;

        $process = function () use ($rows, $headers, &$imported, &$skipped, &$duplicates) {
            foreach ($rows as $index => $row) {
                $lineNumber = $index + 2; // 1-based + header row

                // Guard against malformed rows with wrong column count
                if (count($row) !== count($headers)) {
                    $this->warn("Line {$lineNumber}: column count mismatch (expected " . count($headers) . ", got " . count($row) . ") — skipped");
                    $skipped++;
                    continue;
                }

                $data = array_combine($headers, $row);

                $agentCode = trim($data['agent_code'] ?? $data['codigo_agente'] ?? '');
                $amount = (float) str_replace(',', '.', trim($data['amount'] ?? $data['valor'] ?? 0));
                $description = trim($data['description'] ?? $data['descricao'] ?? 'Dívida histórica importada');

                if (empty($agentCode) || $amount <= 0) {
                    $this->warn("Line {$lineNumber}: skipped (missing agent_code or amount)");
                    $skipped++;
                    continue;
                }

                $user = User::where('agent_code', $agentCode)->first();
                if (!$user) {
                    $this->warn("Line {$lineNumber}: agent_code '{$agentCode}' not found — skipped");
                    $skipped++;
                    continue;
                }

                // Idempotency check: skip if an identical imported entry already exists for this user.
                // This prevents double-counting when the same CSV is re-run.
                $alreadyExists = CancellationDebtBalance::where('user_id', $user->id)
                    ->where('entry_type', 'imported')
                    ->where('amount', $amount)
                    ->where('description', $description)
                    ->exists();

                if ($alreadyExists && !$this->option('force')) {
                    $this->warn("Line {$lineNumber}: Agent {$agentCode} ({$user->name}) — duplicate entry detected, skipped (use --force to override)");
                    $duplicates++;
                    continue;
                }

                $this->line("  Agent {$agentCode} ({$user->name}): +{$amount}€");

                if (!$this->option('dry-run')) {
                    // Use lockForUpdate() to prevent concurrent imports from reading the same
                    // balance and producing duplicate running totals.
                    $latestEntry = CancellationDebtBalance::where('user_id', $user->id)
                        ->lockForUpdate()
                        ->orderByDesc('id')
                        ->first();
                    $currentBalance = $latestEntry ? (float) $latestEntry->balance_after : 0.0;
                    $newBalance = $currentBalance + $amount;

                    CancellationDebtBalance::create([
                        'user_id' => $user->id,
                        'entry_type' => 'imported',
                        'amount' => $amount,
                        'balance_after' => $newBalance,
                        'description' => $description,
                        'commission_id' => null,
                        'performed_by' => null,
                    ]);

                    Log::info("ImportCancellationDebt: imported {$amount}€ for user {$user->name} (ID: {$user->id}), balance now {$newBalance}€");
                }

                $imported++;
            }
        };

        if ($this->option('dry-run')) {
            $process();
        } else {
            DB::transaction($process);
        }

        $this->info("Done. Imported: {$imported}, Skipped: {$skipped}, Duplicates: {$duplicates}");

        return Command::SUCCESS;
    }
}
