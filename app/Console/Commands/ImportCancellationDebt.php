<?php

namespace App\Console\Commands;

use App\Models\CancellationDebtBalance;
use App\Models\User;
use Illuminate\Console\Command;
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

        foreach ($rows as $index => $row) {
            $data = array_combine($headers, $row);

            $agentCode = trim($data['agent_code'] ?? $data['codigo_agente'] ?? '');
            $amount = (float) str_replace(',', '.', trim($data['amount'] ?? $data['valor'] ?? 0));
            $description = trim($data['description'] ?? $data['descricao'] ?? 'Dívida histórica importada');

            if (empty($agentCode) || $amount <= 0) {
                $this->warn("Row " . ($index + 1) . ": skipped (missing agent_code or amount)");
                $skipped++;
                continue;
            }

            $user = User::where('agent_code', $agentCode)->first();
            if (!$user) {
                $this->warn("Row " . ($index + 1) . ": agent_code '{$agentCode}' not found — skipped");
                $skipped++;
                continue;
            }

            $this->line("  Agent {$agentCode} ({$user->name}): +{$amount}€");

            if (!$this->option('dry-run')) {
                $currentBalance = CancellationDebtBalance::latestBalanceFor($user->id);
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

        $this->info("Done. Imported: {$imported}, Skipped: {$skipped}");

        return Command::SUCCESS;
    }
}
