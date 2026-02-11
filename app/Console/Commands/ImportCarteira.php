<?php

namespace App\Console\Commands;

use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyPriceHistory;
use App\Models\PolicyStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class ImportCarteira extends Command
{
    protected $signature = 'import:carteira
        {path=docs/carteira.xlsx : Path to the carteira Excel file}
        {--dry-run : Parse and validate without inserting}
        {--agent= : Import only a specific agent code}
        {--force : Overwrite existing policies instead of skipping}';

    protected $description = 'Import historical wallet data from the carteira Excel file';

    private array $stats = [
        'sheets_processed' => 0,
        'sheets_skipped' => 0,
        'agents_matched' => 0,
        'agents_not_found' => [],
        'policies_created' => 0,
        'policies_skipped' => 0,
        'policies_updated' => 0,
        'policies_errors' => 0,
        'users_dates_updated' => 0,
        'debts_found' => [],
        'agent_summaries' => [],
        'warnings' => [],
    ];

    /**
     * Excel type code → InsuranceType slug mapping.
     * B suffix = base_api, C suffix = complementary_api.
     */
    private const TYPE_CODE_MAP = [
        'VHB'  => ['slug' => 'home-life', 'field' => 'base_api'],
        'VHC'  => ['slug' => 'home-life', 'field' => 'complementary_api'],
        'VH'   => ['slug' => 'home-life', 'field' => 'base_api'],
        'VPB'  => ['slug' => 'full-life', 'field' => 'base_api'],
        'VPC'  => ['slug' => 'full-life', 'field' => 'complementary_api'],
        'VP'   => ['slug' => 'full-life', 'field' => 'base_api'],
        'SH'   => ['slug' => 'health-hospitalization', 'field' => 'base_api'],
        'IA'   => ['slug' => 'personal-accidents', 'field' => 'base_api'],
        'AI'   => ['slug' => 'personal-accidents', 'field' => 'base_api'],
        'ID'   => ['slug' => 'personal-accidents', 'field' => 'base_api'],
        'HA'   => ['slug' => 'personal-accidents', 'field' => 'base_api'],
        'HD'   => ['slug' => 'personal-accidents', 'field' => 'base_api'],
        'VPH'  => ['slug' => 'full-life', 'field' => 'base_api'],
        'VBC'  => ['slug' => 'home-life', 'field' => 'complementary_api'],
    ];

    private const PAYMENT_SPLITTING_MAP = [
        'Mensal' => 'Mensal',
        'Trimestral' => 'Trimestral',
        'Semestral' => 'Semestral',
        'Anual' => 'Anual',
    ];

    private array $insuranceTypeCache = [];
    private array $paymentSplittingCache = [];
    private ?int $activeStatusId = null;
    private ?int $cancelledStatusId = null;

    public function handle()
    {
        $path = $this->argument('path');
        $isDryRun = $this->option('dry-run');
        $agentFilter = $this->option('agent');
        $force = $this->option('force');

        if (!file_exists($path)) {
            $this->error("File not found: {$path}");
            return 1;
        }

        $this->info($isDryRun ? '=== DRY RUN MODE ===' : '=== IMPORTING CARTEIRA ===');
        $this->info("File: {$path}");

        // Pre-load lookup caches
        $this->loadCaches();

        // First pass: read sheet names only (low memory)
        $reader = IOFactory::createReaderForFile($path);
        $sheetNames = $reader->listWorksheetNames($path);

        $this->info("Found " . count($sheetNames) . " sheets");

        // Determine which sheets to process
        $sheetsToProcess = [];
        foreach ($sheetNames as $sheetName) {
            if (str_contains($sheetName, 'Total L&F')) {
                $this->logVerbose("Skipping summary sheet: {$sheetName}");
                $this->stats['sheets_skipped']++;
                continue;
            }

            $agentCode = $this->extractAgentCode($sheetName);
            if ($agentCode === null) {
                $this->logVerbose("Could not extract agent code from: {$sheetName}");
                $this->stats['sheets_skipped']++;
                continue;
            }

            if ($agentFilter !== null && (string) $agentCode !== (string) $agentFilter) {
                continue;
            }

            $sheetsToProcess[] = ['name' => $sheetName, 'agent_code' => $agentCode];
        }

        $this->info("Sheets to process: " . count($sheetsToProcess));

        $progressBar = $this->output->createProgressBar(count($sheetsToProcess));
        $progressBar->start();

        // Process one sheet at a time to minimize memory usage
        foreach ($sheetsToProcess as $sheetInfo) {
            $progressBar->advance();

            $sheetReader = IOFactory::createReaderForFile($path);
            $sheetReader->setLoadSheetsOnly([$sheetInfo['name']]);
            $spreadsheet = $sheetReader->load($path);

            $sheet = $spreadsheet->getActiveSheet();
            $this->processSheet($sheet, $sheetInfo['agent_code'], $isDryRun, $force);
            $this->stats['sheets_processed']++;

            // Free memory after each sheet
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet, $sheetReader);
        }

        $progressBar->finish();
        $this->newLine(2);

        $this->printSummary();

        return 0;
    }

    private function loadCaches(): void
    {
        // Cache InsuranceType records by slug
        InsuranceType::all()->each(function ($type) {
            $this->insuranceTypeCache[$type->slug] = $type;
        });

        // Cache PaymentSplitting records by name
        PaymentSplitting::all()->each(function ($splitting) {
            $this->paymentSplittingCache[$splitting->name] = $splitting;
        });

        // Cache PolicyStatus IDs
        $this->activeStatusId = PolicyStatus::where('slug', 'active')->value('id');
        $this->cancelledStatusId = PolicyStatus::where('slug', 'cancelled')->value('id');

        if (!$this->activeStatusId || !$this->cancelledStatusId) {
            $this->error("PolicyStatus records not found. Run seeders first.");
            exit(1);
        }
    }

    private function extractAgentCode(string $sheetName): ?int
    {
        // Match "Carteira do Agente 001" → 1
        if (preg_match('/Carteira\s+do\s+Agente\s+(\d+)/i', $sheetName, $matches)) {
            return (int) $matches[1];
        }
        return null;
    }

    private function processSheet($sheet, int $agentCode, bool $isDryRun, bool $force): void
    {
        // Read metadata first — needed even if user not found (for name in reports)
        $metadata = $this->readMetadata($sheet, $agentCode);
        $excelName = trim((string) ($sheet->getCell('C3')->getValue() ?? ''));

        // Match agent to user — try multiple formats:
        // Excel "001" extracts as 1 → DB might store as "1", "001", or "1001" (1000+N)
        $codesToTry = [
            (string) $agentCode,
            str_pad($agentCode, 3, '0', STR_PAD_LEFT),
            (string) (1000 + $agentCode),
        ];
        $user = User::whereIn('agent_code', $codesToTry)->first();

        if (!$user) {
            $this->stats['agents_not_found'][] = [
                'code' => $agentCode,
                'excel_name' => $excelName,
            ];
            $this->addWarning("Agent {$agentCode} ({$excelName}): No matching user in database");
            return;
        }

        $this->stats['agents_matched']++;
        $displayName = $user->name ?: $excelName;

        $this->logVerbose("Agent {$agentCode} ({$displayName}): Entry date={$metadata['entry_date']}, Portfolio={$metadata['portfolio_total']}");

        // Warn if entry date could not be parsed
        if (!$metadata['entry_date']) {
            $this->addWarning("Agent {$agentCode} ({$displayName}): Could not parse entry date from Excel");
        }

        if ($metadata['debt']) {
            $this->stats['debts_found'][] = [
                'agent_code' => $agentCode,
                'name' => $displayName,
                'debt' => $metadata['debt'],
            ];
        }

        // Update user dates from Excel
        if (!$isDryRun && $metadata['entry_date']) {
            $this->updateUserDates($user, $metadata['entry_date']);
        }

        // Read and pair policy rows
        $policyGroups = $this->readAndPairPolicies($sheet);

        if (empty($policyGroups)) {
            $this->addWarning("Agent {$agentCode} ({$displayName}): No policies found in sheet");
        }

        // Create policy records
        $agentCreated = 0;
        $agentSkipped = 0;
        $agentErrors = 0;
        $agentCancelled = 0;
        $agentTotal = 0;

        foreach ($policyGroups as $policyNumber => $policyData) {
            $result = $this->createOrUpdatePolicy($policyData, $user, $isDryRun, $force);
            if ($result === 'created') {
                $agentCreated++;
                $agentTotal += $policyData['base_api'] + $policyData['complementary_api'];
                if (!$policyData['is_active']) {
                    $agentCancelled++;
                }
            } elseif ($result === 'skipped') {
                $agentSkipped++;
            } elseif ($result === 'updated') {
                $this->stats['policies_updated']++;
            } elseif ($result === 'error') {
                $agentErrors++;
            }
        }

        // Store per-agent summary for final report
        $this->stats['agent_summaries'][] = [
            'code' => $agentCode,
            'name' => $displayName,
            'entry_date' => $metadata['entry_date'] ? $metadata['entry_date']->format('Y-m-d') : 'PARSE ERROR',
            'excel_total' => round($metadata['portfolio_total'], 2),
            'imported_total' => round($agentTotal, 2),
            'created' => $agentCreated,
            'cancelled' => $agentCancelled,
            'skipped' => $agentSkipped,
            'errors' => $agentErrors,
            'debt' => $metadata['debt'],
        ];

        $this->logVerbose(
            "Agent {$agentCode}: {$agentCreated} created" .
            ($agentCancelled ? " ({$agentCancelled} cancelled)" : '') .
            ", {$agentSkipped} skipped" .
            ($agentErrors ? ", {$agentErrors} errors" : '')
        );
    }

    private function readMetadata($sheet, int $agentCode): array
    {
        $entryDate = null;
        $portfolioTotal = 0;
        $debt = null;

        // Find entry date (look for "Data" label in rows 3-6)
        for ($row = 3; $row <= 6; $row++) {
            $label = strtolower((string) ($sheet->getCell("A{$row}")->getValue() ?? ''));
            if (str_contains($label, 'data') && (str_contains($label, 'entrada') || str_contains($label, 'registo'))) {
                // Skip "Ultimo Registot" — we want "Data Entrada" / "Data de Entrada"
                if (str_contains($label, 'ultimo') || str_contains($label, 'último')) {
                    continue;
                }
                $entryDateRaw = $sheet->getCell("B{$row}")->getValue() ?? $sheet->getCell("C{$row}")->getValue();
                if ($entryDateRaw) {
                    $entryDate = $this->parseDate($entryDateRaw);
                }
                break;
            }
        }

        // Row 5: Check for debt (Dívida a L&F Lda) — present on some sheets, shifts rows down by 1
        $row5Label = strtolower((string) ($sheet->getCell('A5')->getValue() ?? ''));
        if (str_contains($row5Label, 'vida') || str_contains($row5Label, 'divida') || str_contains($row5Label, 'dívida')) {
            $debtValue = $sheet->getCell('B5')->getValue() ?? $sheet->getCell('C5')->getValue();
            if ($debtValue) {
                $debt = $this->parseNumber($debtValue);
            }
        }

        // Find portfolio total (look in rows 5-7 for "Carteira do Agente")
        for ($row = 5; $row <= 8; $row++) {
            $label = (string) ($sheet->getCell("A{$row}")->getValue() ?? '');
            if (str_contains(strtolower($label), 'carteira')) {
                $totalRaw = $sheet->getCell("B{$row}")->getValue() ?? $sheet->getCell("C{$row}")->getValue();
                if ($totalRaw) {
                    $portfolioTotal = $this->parseNumber($totalRaw);
                }
                break;
            }
        }

        return [
            'entry_date' => $entryDate,
            'portfolio_total' => $portfolioTotal,
            'debt' => $debt,
        ];
    }

    private function updateUserDates(User $user, Carbon $entryDate): void
    {
        $updated = false;

        if (!$user->register_date || $user->register_date != $entryDate->format('Y-m-d')) {
            $user->register_date = $entryDate;
            $updated = true;
        }

        if (!$user->unlock_start_date || $user->unlock_start_date != $entryDate->format('Y-m-d')) {
            $user->unlock_start_date = $entryDate;
            $updated = true;
        }

        if ($updated) {
            $user->save();
            $this->stats['users_dates_updated']++;
            $this->logVerbose("Updated dates for {$user->name}: register_date={$entryDate->format('Y-m-d')}, unlock_start_date={$entryDate->format('Y-m-d')}");
        }
    }

    private function readAndPairPolicies($sheet): array
    {
        $highestRow = $sheet->getHighestRow();
        $rawRows = [];

        // Find header row (look for "Apólice" or "Nº" in column A — varies per sheet)
        $dataStartRow = null;
        for ($row = 4; $row <= 15; $row++) {
            $headerVal = strtolower((string) ($sheet->getCell("A{$row}")->getValue() ?? ''));
            if (str_contains($headerVal, 'lice') || str_contains($headerVal, 'pol') || str_contains($headerVal, 'n.') || $headerVal === 'nº') {
                $dataStartRow = $row + 1;
                break;
            }
        }

        if ($dataStartRow === null) {
            // Fallback: find first row with a policy number pattern (NN/NNNNNN)
            for ($row = 6; $row <= 15; $row++) {
                $cellVal = trim((string) ($sheet->getCell("A{$row}")->getValue() ?? ''));
                if (preg_match('/^\d+\/\d+$/', $cellVal)) {
                    $dataStartRow = $row;
                    break;
                }
            }
        }

        if ($dataStartRow === null) {
            return [];
        }

        for ($row = $dataStartRow; $row <= $highestRow; $row++) {
            $policyNumber = trim((string) ($sheet->getCell("A{$row}")->getValue() ?? ''));

            // Skip empty rows and totals
            if (empty($policyNumber) || str_contains(strtolower($policyNumber), 'total') || str_contains(strtolower($policyNumber), 'carteira')) {
                continue;
            }

            $typeCode = $this->normalizeTypeCode((string) ($sheet->getCell("C{$row}")->getValue() ?? ''));
            $startDateRaw = $sheet->getCell("B{$row}")->getValue();
            $nif = trim((string) ($sheet->getCell("D{$row}")->getValue() ?? ''));
            $splitting = trim((string) ($sheet->getCell("E{$row}")->getValue() ?? ''));
            $chargedAmount = $this->parseNumber($sheet->getCell("F{$row}")->getValue());

            // Column G often has formulas (e.g. "=F10*2") — use getCalculatedValue()
            $gCell = $sheet->getCell("G{$row}");
            $gValue = $gCell->getValue();
            if (is_string($gValue) && str_starts_with($gValue, '=')) {
                try {
                    $annualizedAmount = (float) $gCell->getCalculatedValue();
                } catch (\Exception $e) {
                    // Fallback: derive from charged amount and splitting
                    $annualizedAmount = $this->deriveAnnualizedAmount($chargedAmount, $splitting);
                }
            } else {
                $annualizedAmount = $this->parseNumber($gValue);
            }
            $statusRaw = trim((string) ($sheet->getCell("H{$row}")->getValue() ?? ''));
            $cancelDateRaw = $sheet->getCell("I{$row}")->getValue();

            $startDate = $this->parseDate($startDateRaw);
            $cancelDate = $this->parseDate($cancelDateRaw);
            $isActive = $this->isActive($statusRaw);

            $rawRows[] = [
                'policy_number' => $policyNumber,
                'type_code' => $typeCode,
                'start_date' => $startDate,
                'nif' => $nif,
                'splitting' => $splitting,
                'charged_amount' => $chargedAmount,
                'annualized_amount' => $annualizedAmount,
                'is_active' => $isActive,
                'cancel_date' => $cancelDate,
            ];
        }

        // Group by policy number and merge paired entries
        return $this->pairPolicies($rawRows);
    }

    private function pairPolicies(array $rawRows): array
    {
        $groups = [];

        foreach ($rawRows as $row) {
            $policyNumber = $row['policy_number'];

            if (!isset($groups[$policyNumber])) {
                $groups[$policyNumber] = [
                    'policy_number' => $policyNumber,
                    'start_date' => $row['start_date'],
                    'nif' => $row['nif'],
                    'splitting' => $row['splitting'],
                    'is_active' => $row['is_active'],
                    'cancel_date' => $row['cancel_date'],
                    'base_api' => 0,
                    'complementary_api' => 0,
                    'insurance_slug' => null,
                    'type_codes' => [],
                    'raw_rows' => [],
                ];
            }

            $group = &$groups[$policyNumber];
            $group['type_codes'][] = $row['type_code'];
            $group['raw_rows'][] = [
                'type_code' => $row['type_code'],
                'charged_amount' => $row['charged_amount'],
                'annualized_amount' => $row['annualized_amount'],
            ];

            // Determine which field this row's amount goes to
            $mapping = self::TYPE_CODE_MAP[$row['type_code']] ?? null;
            if ($mapping) {
                $group['insurance_slug'] = $mapping['slug'];
                $field = $mapping['field'];
                $group[$field] += $row['annualized_amount'];
            } else {
                // Fallback: extract rv_code prefix from policy number (e.g. "93/045685" → "93")
                $resolved = false;
                if (preg_match('/^(\d+)\//', $policyNumber, $m)) {
                    $rvCode = $m[1];
                    $insuranceType = $this->insuranceTypeCache
                        ? collect($this->insuranceTypeCache)->first(fn($t) => $t->rv_code === $rvCode)
                        : InsuranceType::where('rv_code', $rvCode)->first();

                    if ($insuranceType) {
                        $group['insurance_slug'] = $insuranceType->slug;
                        $group['base_api'] += $row['annualized_amount'];
                        $resolved = true;
                        $this->logVerbose("Resolved unknown type code '{$row['type_code']}' via rv_code {$rvCode} → {$insuranceType->slug}");
                    }
                }

                if (!$resolved) {
                    $this->addWarning("Unknown type code: {$row['type_code']} for policy {$policyNumber}");
                    $group['base_api'] += $row['annualized_amount'];
                }
            }

            // Use metadata from whichever row provides it
            if (!$group['start_date'] && $row['start_date']) {
                $group['start_date'] = $row['start_date'];
            }
            if (empty($group['nif']) && !empty($row['nif'])) {
                $group['nif'] = $row['nif'];
            }
            if (empty($group['splitting']) && !empty($row['splitting'])) {
                $group['splitting'] = $row['splitting'];
            }
            // If any row says cancelled, mark as cancelled
            if (!$row['is_active']) {
                $group['is_active'] = false;
                if ($row['cancel_date'] && !$group['cancel_date']) {
                    $group['cancel_date'] = $row['cancel_date'];
                }
            }
        }

        return $groups;
    }

    private function createOrUpdatePolicy(array $data, User $user, bool $isDryRun, bool $force): string
    {
        $existing = Policy::where('number', $data['policy_number'])->first();

        if ($existing && !$force) {
            $this->stats['policies_skipped']++;
            $this->logVerbose("  Skip existing: {$data['policy_number']}");
            return 'skipped';
        }

        // Resolve InsuranceType
        $insuranceType = $this->insuranceTypeCache[$data['insurance_slug']] ?? null;
        if (!$insuranceType) {
            $this->addWarning("No InsuranceType for slug '{$data['insurance_slug']}' - policy {$data['policy_number']}");
            $this->stats['policies_errors']++;
            return 'error';
        }

        // Resolve PaymentSplitting
        $paymentSplitting = null;
        $splittingName = self::PAYMENT_SPLITTING_MAP[$data['splitting']] ?? null;
        if ($splittingName) {
            $paymentSplitting = $this->paymentSplittingCache[$splittingName] ?? null;
        }

        $policyStatusId = $data['is_active'] ? $this->activeStatusId : $this->cancelledStatusId;

        $policyData = [
            'number' => $data['policy_number'],
            'start_date' => $data['start_date'] ? $data['start_date']->format('Y-m-d') : null,
            'cancel_date' => $data['cancel_date'] ? $data['cancel_date']->format('Y-m-d') : null,
            'base_api' => round($data['base_api'], 4),
            'complementary_api' => round($data['complementary_api'], 4),
            'taxpayer_number' => $data['nif'] ?: '000000000',
            'insurance_type_id' => $insuranceType->id,
            'policy_status_id' => $policyStatusId,
            'payment_splitting_id' => $paymentSplitting?->id,
            'user_id' => $user->id,
            'current_payment_status' => $data['is_active'] ? 'all_paid' : 'cancelled',
            'is_reactivated' => false,
            'real_vida_agent_code' => '28269',
            'import_metadata' => [
                'source' => 'carteira_import',
                'type_codes' => $data['type_codes'],
                'raw_rows' => $data['raw_rows'] ?? [],
                'agent_code' => $user->agent_code,
                'imported_at' => now()->toISOString(),
            ],
        ];

        if ($isDryRun) {
            $typeCodes = implode('+', $data['type_codes']);
            $activeLabel = $data['is_active'] ? '1' : '0';
            $cancelInfo = $data['cancel_date'] ? ' cancel=' . $data['cancel_date']->format('Y-m-d') : '';
            $this->logVerbose("  [DRY] Would create: {$data['policy_number']} ({$typeCodes}) base={$data['base_api']}, comp={$data['complementary_api']}, active={$activeLabel}{$cancelInfo}");
            $this->stats['policies_created']++;
            return 'created';
        }

        if ($existing && $force) {
            $existing->update($policyData);
            $this->logVerbose("  Updated: {$data['policy_number']}");
            return 'updated';
        }

        try {
            $policy = Policy::create($policyData);
            $this->stats['policies_created']++;

            PolicyPriceHistory::create([
                'policy_id' => $policy->id,
                'base_api' => $policy->base_api,
                'complementary_api' => $policy->complementary_api,
                'effective_date' => $policy->start_date ?? now(),
                'source' => 'carteira_import',
            ]);

            $this->logVerbose("  Created: {$data['policy_number']} base={$data['base_api']}, comp={$data['complementary_api']}");
            return 'created';
        } catch (\Exception $e) {
            $this->stats['policies_errors']++;
            $this->error("  Error creating {$data['policy_number']}: {$e->getMessage()}");
            Log::error("ImportCarteira error for policy {$data['policy_number']}: {$e->getMessage()}");
            return 'error';
        }
    }

    private function deriveAnnualizedAmount(float $chargedAmount, string $splitting): float
    {
        $multiplier = match (strtolower(trim($splitting))) {
            'mensal' => 12,
            'trimestral' => 4,
            'semestral' => 2,
            'anual' => 1,
            default => 1,
        };
        return $chargedAmount * $multiplier;
    }

    private function normalizeTypeCode(string $raw): string
    {
        // Remove extra whitespace, uppercase: "V H B" → "VHB", "S H" → "SH"
        return strtoupper(preg_replace('/\s+/', '', trim($raw)));
    }

    private function parseDate($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        // Excel serial date number
        if (is_numeric($value)) {
            try {
                return Carbon::instance(ExcelDate::excelToDateTimeObject($value));
            } catch (\Exception $e) {
                return null;
            }
        }

        $value = trim((string) $value);

        // Try common date formats
        $formats = ['d/m/Y', 'Y-m-d', 'd-m-Y', 'd/m/y'];
        foreach ($formats as $format) {
            try {
                return Carbon::createFromFormat($format, $value);
            } catch (\Exception $e) {
                continue;
            }
        }

        // Try Portuguese text dates like "2 de fevereiro de 2026"
        try {
            return Carbon::parse($value);
        } catch (\Exception $e) {
            return null;
        }
    }

    private function parseNumber($value): float
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_numeric($value)) {
            return (float) $value;
        }

        // Handle European format: "65 754,82 €" → 65754.82
        $value = (string) $value;
        $value = preg_replace('/[€\s]/', '', $value); // Remove currency and spaces
        $value = str_replace('.', '', $value);         // Remove thousand separators
        $value = str_replace(',', '.', $value);        // Convert decimal comma to dot

        return (float) $value;
    }

    private function isActive(string $status): bool
    {
        $normalized = strtolower(trim($status));
        return !in_array($normalized, ['cancelado', 'cancelada', 'não activo', 'nao activo', 'c', 'inactivo', 'inativo']);
    }

    private function addWarning(string $message): void
    {
        $this->stats['warnings'][] = $message;
        $this->warn($message);
        Log::warning("[ImportCarteira] {$message}");
    }

    private function logVerbose(string $message): void
    {
        if ($this->getOutput()->isVerbose()) {
            $this->line($message);
        }
        Log::info("[ImportCarteira] {$message}");
    }

    private function printSummary(): void
    {
        $this->newLine();
        $this->info('=== IMPORT SUMMARY ===');
        $this->table(
            ['Metric', 'Value'],
            [
                ['Sheets processed', $this->stats['sheets_processed']],
                ['Sheets skipped', $this->stats['sheets_skipped']],
                ['Agents matched', $this->stats['agents_matched']],
                ['Agents not found', count($this->stats['agents_not_found'])],
                ['Policies created', $this->stats['policies_created']],
                ['Policies skipped (existing)', $this->stats['policies_skipped']],
                ['Policies updated (--force)', $this->stats['policies_updated']],
                ['Policies with errors', $this->stats['policies_errors']],
                ['User dates updated', $this->stats['users_dates_updated']],
            ]
        );

        // Per-agent breakdown table
        if (!empty($this->stats['agent_summaries'])) {
            $this->newLine();
            $this->info('=== PER-AGENT BREAKDOWN ===');
            $rows = [];
            foreach ($this->stats['agent_summaries'] as $s) {
                $status = [];
                if ($s['errors'] > 0) $status[] = "{$s['errors']} ERR";
                if ($s['entry_date'] === 'PARSE ERROR') $status[] = 'DATE ERR';
                if ($s['debt']) $status[] = "debt €{$s['debt']}";
                $statusStr = implode(', ', $status) ?: 'OK';

                $rows[] = [
                    $s['code'],
                    mb_substr($s['name'], 0, 25),
                    $s['entry_date'],
                    $s['created'],
                    $s['cancelled'],
                    $s['skipped'],
                    number_format($s['imported_total'], 2),
                    number_format($s['excel_total'], 2),
                    $statusStr,
                ];
            }
            $this->table(
                ['Agent', 'Name', 'Entry Date', 'Created', 'Cancelled', 'Skipped', 'Imported €', 'Excel €', 'Status'],
                $rows
            );
        }

        // Agents not found
        if (!empty($this->stats['agents_not_found'])) {
            $this->newLine();
            $this->warn('=== AGENTS NOT FOUND IN DATABASE ===');
            foreach ($this->stats['agents_not_found'] as $agent) {
                $this->warn("  Agent {$agent['code']}: {$agent['excel_name']}");
            }
        }

        // Debts
        if (!empty($this->stats['debts_found'])) {
            $this->newLine();
            $this->warn('=== DEBTS (Dívida a L&F Lda) ===');
            foreach ($this->stats['debts_found'] as $debt) {
                $this->warn("  Agent {$debt['agent_code']} ({$debt['name']}): €{$debt['debt']}");
            }
        }

        // All warnings recap
        if (!empty($this->stats['warnings'])) {
            $this->newLine();
            $this->error('=== WARNINGS (' . count($this->stats['warnings']) . ') ===');
            foreach ($this->stats['warnings'] as $w) {
                $this->warn("  - {$w}");
            }
        }
    }
}
