<?php

namespace App\Console\Commands;

use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyPriceHistory;
use App\Models\PolicyStatus;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class ImportUnassignedPolicies extends Command
{
    protected $signature = 'import:unassigned-policies
        {path : Path to the Excel file}
        {--dry-run : Preview without inserting}';

    protected $description = 'Import policies from the company-wide Excel sheet that are not yet in the database, assigning them to Francisco Barbosa (agent 001)';

    private const TARGET_USER_ID = 1;

    // Normalized type codes (all whitespace stripped before lookup)
    private const TYPE_CODE_MAP = [
        'VHB' => ['slug' => 'home-life', 'field' => 'base_api'],
        'VHC' => ['slug' => 'home-life', 'field' => 'complementary_api'],
        'VH'  => ['slug' => 'home-life', 'field' => 'base_api'],
        'VBC' => ['slug' => 'home-life', 'field' => 'complementary_api'],
        'VPB' => ['slug' => 'full-life', 'field' => 'base_api'],
        'VPC' => ['slug' => 'full-life', 'field' => 'complementary_api'],
        'VP'  => ['slug' => 'full-life', 'field' => 'base_api'],
        'VPH' => ['slug' => 'full-life', 'field' => 'base_api'],
        'SH'  => ['slug' => 'health-hospitalization', 'field' => 'base_api'],
        'HS'  => ['slug' => 'health-hospitalization', 'field' => 'base_api'],
        'IA'  => ['slug' => 'personal-accidents', 'field' => 'base_api'],
        'AI'  => ['slug' => 'personal-accidents', 'field' => 'base_api'],
        'ID'  => ['slug' => 'personal-accidents', 'field' => 'base_api'],
        'HA'  => ['slug' => 'personal-accidents', 'field' => 'base_api'],
        'HD'  => ['slug' => 'personal-accidents', 'field' => 'base_api'],
    ];

    public function handle()
    {
        $path = $this->argument('path');
        $isDryRun = $this->option('dry-run');

        if (!file_exists($path)) {
            $this->error("File not found: {$path}");
            return 1;
        }

        $this->info($isDryRun ? '=== DRY RUN MODE ===' : '=== IMPORTING UNASSIGNED POLICIES ===');

        $insuranceTypes = InsuranceType::all()->keyBy('slug');
        $paymentSplittings = PaymentSplitting::all()->keyBy('name');
        $activeStatusId = PolicyStatus::where('slug', 'active')->first()?->id;
        $cancelledStatusId = PolicyStatus::where('slug', 'cancelled')->first()?->id;

        if (!$activeStatusId || !$cancelledStatusId) {
            $this->error('Could not find policy statuses');
            return 1;
        }

        $existingPolicies = Policy::pluck('number', 'number');

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $sheetNames = $reader->listWorksheetNames($path);
        $lastSheetName = end($sheetNames);
        $reader->setLoadSheetsOnly([$lastSheetName]);
        $spreadsheet = $reader->load($path);
        $lastSheet = $spreadsheet->getActiveSheet();
        $this->info("Reading sheet: {$lastSheetName}");

        $grouped = [];
        $highestRow = $lastSheet->getHighestRow();

        for ($row = 9; $row <= $highestRow; $row++) {
            $policyNumber = trim((string) $lastSheet->getCell("A{$row}")->getValue());
            if (!$policyNumber || !str_contains($policyNumber, '/')) {
                continue;
            }

            if ($existingPolicies->has($policyNumber)) {
                continue;
            }

            $rawDate = $lastSheet->getCell("B{$row}")->getValue();
            $typeCode = trim((string) $lastSheet->getCell("C{$row}")->getValue());
            $nif = trim((string) $lastSheet->getCell("D{$row}")->getValue());
            $splitting = trim((string) $lastSheet->getCell("E{$row}")->getValue());
            $annualized = (float) $lastSheet->getCell("G{$row}")->getValue();
            $status = trim((string) $lastSheet->getCell("H{$row}")->getValue());
            $cancelDate = $lastSheet->getCell("I{$row}")->getValue();

            $startDate = $this->parseExcelDate($rawDate);
            $parsedCancelDate = $this->parseExcelDate($cancelDate);

            $typeInfo = self::TYPE_CODE_MAP[$this->normalizeTypeCode($typeCode)] ?? null;
            if (!$typeInfo) {
                $this->warn("  Unknown type code '{$typeCode}' for policy {$policyNumber} — skipping row");
                continue;
            }

            if (!isset($grouped[$policyNumber])) {
                $grouped[$policyNumber] = [
                    'number' => $policyNumber,
                    'start_date' => $startDate,
                    'nif' => $nif,
                    'splitting' => $splitting,
                    'status' => $status,
                    'cancel_date' => $parsedCancelDate,
                    'base_api' => 0,
                    'complementary_api' => 0,
                    'insurance_slug' => $typeInfo['slug'],
                    'type_codes' => [],
                ];
            }

            if ($typeInfo['field'] === 'base_api') {
                $grouped[$policyNumber]['base_api'] += $annualized;
            } else {
                $grouped[$policyNumber]['complementary_api'] += $annualized;
            }

            $grouped[$policyNumber]['type_codes'][] = $typeCode;

            if ($startDate && !$grouped[$policyNumber]['start_date']) {
                $grouped[$policyNumber]['start_date'] = $startDate;
            }
            if ($parsedCancelDate) {
                $grouped[$policyNumber]['cancel_date'] = $parsedCancelDate;
            }
            if ($this->isCancelled($status)) {
                $grouped[$policyNumber]['status'] = $status;
            }
        }

        $this->info("Found " . count($grouped) . " policies to import");

        if (count($grouped) === 0) {
            $this->info('Nothing to import.');
            return 0;
        }

        $cancelledCount = collect($grouped)->filter(fn($p) => $this->isCancelled($p['status']))->count();
        $activeCount = count($grouped) - $cancelledCount;

        $this->table(
            ['#', 'Nº Apólice', 'Data', 'Tipo', 'NIF', 'Base API', 'Comp API', 'Estado'],
            collect($grouped)->values()->map(fn($p, $i) => [
                $i + 1,
                $p['number'],
                $p['start_date'] ?? '—',
                $p['insurance_slug'],
                $p['nif'],
                number_format($p['base_api'], 2),
                number_format($p['complementary_api'], 2),
                $this->isCancelled($p['status']) ? 'Cancelada' : 'Ativa',
            ])->toArray()
        );

        if ($isDryRun) {
            $this->info("DRY RUN complete. {$activeCount} active, {$cancelledCount} cancelled.");
            return 0;
        }

        $created = 0;
        DB::beginTransaction();
        try {
            foreach ($grouped as $data) {
                $cancelled = $this->isCancelled($data['status']);
                $insuranceType = $insuranceTypes->get($data['insurance_slug']);
                $splittingModel = $paymentSplittings->get($data['splitting']);

                if (!$insuranceType) {
                    $this->warn("  No insurance type for slug '{$data['insurance_slug']}' on policy {$data['number']}");
                }
                if (!$splittingModel) {
                    $this->warn("  No payment splitting for '{$data['splitting']}' on policy {$data['number']}");
                }

                $policy = Policy::create([
                    'number' => $data['number'],
                    'user_id' => self::TARGET_USER_ID,
                    'start_date' => $data['start_date'],
                    'cancel_date' => $cancelled ? $data['cancel_date'] : null,
                    'base_api' => round($data['base_api'], 4),
                    'complementary_api' => round($data['complementary_api'], 4),
                    'insurance_type_id' => $insuranceType?->id,
                    'policy_status_id' => $cancelled ? $cancelledStatusId : $activeStatusId,
                    'payment_splitting_id' => $splittingModel?->id,
                    'taxpayer_number' => $data['nif'],
                    'import_metadata' => [
                        'source' => 'company_sheet_import',
                        'type_codes' => array_unique($data['type_codes']),
                        'imported_at' => now()->toDateTimeString(),
                        'source_sheet' => $lastSheetName,
                    ],
                ]);

                PolicyPriceHistory::create([
                    'policy_id' => $policy->id,
                    'base_api' => round($data['base_api'], 4),
                    'complementary_api' => round($data['complementary_api'], 4),
                    'effective_date' => $data['start_date'],
                    'source' => 'company_sheet_import',
                ]);

                $created++;
            }

            DB::commit();
            $this->info("Successfully imported {$created} policies.");
        } catch (\Exception $e) {
            DB::rollBack();
            $this->error("Import failed: " . $e->getMessage());
            return 1;
        }

        return 0;
    }

    private function normalizeTypeCode(string $raw): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($raw)));
    }

    private function isCancelled(string $status): bool
    {
        return stripos($status, 'cancel') !== false || stripos($status, 'anula') !== false;
    }

    private function parseExcelDate($value): ?string
    {
        if (!$value) {
            return null;
        }
        try {
            if (is_numeric($value)) {
                return Carbon::instance(ExcelDate::excelToDateTimeObject($value))->format('Y-m-d');
            }
            if ($value instanceof \DateTimeInterface) {
                return Carbon::instance($value)->format('Y-m-d');
            }
        } catch (\Exception $e) {
            // Unparseable date
        }
        return null;
    }
}
